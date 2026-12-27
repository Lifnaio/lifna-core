<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\DataTransferRefused;
use App\Http\Controllers\Api\Concerns\AuthorisesLocalAccessTokens;
use App\Http\Controllers\Controller;
use App\Models\DataTransfer;
use App\Models\Environment;
use App\Services\DataTransferService;
use App\Services\LocalAccessTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Transfers for environments on Pods. The client moves the data itself, with links to object storage. */
class DdevTransferController extends Controller
{
    use AuthorisesLocalAccessTokens;

    public function __construct(private readonly DataTransferService $transfers, private readonly LocalAccessTokenService $tokens) {}

    public function store(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        $push = $request->input('direction') === DataTransfer::PUSH;
        [$site, $env, $token, $user] = $this->authorise($request, $siteSlug, $envSlug, $push ? LocalAccessTokenService::ABILITY_PUSH : LocalAccessTokenService::ABILITY_PULL);
        $validated = $request->validate([
            'direction' => ['required', Rule::in([DataTransfer::PUSH, DataTransfer::PULL])],
            'kinds' => ['required_if:direction,pull', 'array', 'min:1'],
            'kinds.*' => ['distinct', Rule::in(DataTransferService::KINDS)],
            'archives' => ['required_if:direction,push', 'array:db,files', 'min:1'],
            'archives.*.bytes' => ['required', 'integer', 'min:1', 'max:' . DataTransferService::MAX_ARCHIVE_BYTES],
            'archives.*.sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'confirm' => ['nullable', 'string', 'max:200'],
        ]);
        abort_unless($this->transfers->handles($env), 409, 'This environment uses the older upload and download addresses.');
        abort_unless($site->usesMariadb(), 409, 'DDEV provider database sync requires a MariaDB-backed Lifna environment.');

        $metadata = [
            'source' => 'ddev_api',
            'local_access_token_id' => $token->id,
            'ip' => $request->ip(),
            'user_agent' => substr($request->userAgent() ?? '', 0, 255),
        ];
        try {
            $transfer = $push
                ? $this->transfers->startPush($env, $user, array_map(
                    fn (array $archive): array => ['bytes' => (int) $archive['bytes'], 'sha256' => $archive['sha256']],
                    $validated['archives'],
                ), $validated['confirm'] ?? null, $metadata)
                : $this->transfers->startPull($env, $user, array_values($validated['kinds']), $metadata);
        } catch (DataTransferRefused $e) {
            abort($e->status, $e->getMessage());
        }

        return response()->json($this->payload($transfer), 201);
    }

    public function show(Request $request, string $siteSlug, string $envSlug, string $ulid): JsonResponse
    {
        return response()->json($this->payload($this->find($request, $siteSlug, $envSlug, $ulid)));
    }

    public function complete(Request $request, string $siteSlug, string $envSlug, string $ulid): JsonResponse
    {
        $transfer = $this->find($request, $siteSlug, $envSlug, $ulid);
        abort_unless($transfer->direction === DataTransfer::PUSH, 409, 'Only an upload can be completed.');
        try {
            $this->transfers->finishUpload($transfer);
        } catch (DataTransferRefused $e) {
            abort($e->status, $e->getMessage());
        }

        return response()->json($this->payload($transfer->refresh()), 202);
    }

    /** The client is done with a download, so the copy doesn't have to wait out its day in storage. */
    public function destroy(Request $request, string $siteSlug, string $envSlug, string $ulid): JsonResponse
    {
        $transfer = $this->find($request, $siteSlug, $envSlug, $ulid);
        abort_unless($transfer->direction === DataTransfer::PULL && in_array($transfer->status, ['complete', 'failed'], true), 409, 'This transfer is still running.');
        $this->transfers->deleteArchives($transfer);

        return response()->json(['ok' => true]);
    }

    private function find(Request $request, string $siteSlug, string $envSlug, string $ulid): DataTransfer
    {
        // The direction decides which ability is needed, but only a token that works here may learn it.
        $transfer = DataTransfer::where('ulid', $ulid)->first();
        [, $env, $token] = $this->authorise($request, $siteSlug, $envSlug, $transfer?->direction === DataTransfer::PUSH ? LocalAccessTokenService::ABILITY_PUSH : LocalAccessTokenService::ABILITY_PULL);
        abort_unless($transfer instanceof DataTransfer && $transfer->environment_id === $env->id && $transfer->user_id === $token->user_id, 404, 'Unknown transfer.');

        return $transfer;
    }

    /** @return array<string, mixed> */
    private function payload(DataTransfer $transfer): array
    {
        $env = $transfer->environment;

        return array_filter([
            'id' => $transfer->ulid,
            'direction' => $transfer->direction,
            'status' => in_array($transfer->status, ['queued', 'running', 'recovering'], true) ? 'working' : $transfer->status,
            'message' => $transfer->status === 'failed' ? $transfer->error : $transfer->action?->message,
            'scrubbed' => $transfer->scrubbed,
            'environment_type' => $env instanceof Environment ? $env->type : null,
            'uploads' => $transfer->status === 'uploading' ? $this->transfers->missingParts($transfer) : null,
            'downloads' => $this->transfers->downloads($transfer) ?: null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
