<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\McpClient;
use App\Models\McpGrant;
use App\Models\Site;
use App\Models\User;
use App\Services\Mcp\McpOAuthService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use InvalidArgumentException;

class McpOAuthController extends Controller
{
    public function __construct(private readonly McpOAuthService $oauth) {}

    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource' => route('api.mcp'),
            'authorization_servers' => [url('/')],
            'scopes_supported' => McpGrant::SCOPES,
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Lifna',
        ]);
    }

    public function authorizationServer(): JsonResponse
    {
        return response()->json([
            'issuer' => url('/'),
            'authorization_endpoint' => route('mcp.oauth.authorize'),
            'token_endpoint' => route('mcp.oauth.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'scopes_supported' => McpGrant::SCOPES,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'client_name' => ['nullable', 'string', 'max:200'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:5'],
            'redirect_uris.*' => ['required', 'string', 'max:2048'],
        ]);

        if ($validator->fails()) {
            return $this->oauthError('invalid_client_metadata', $validator->errors()->first(), 400);
        }

        try {
            $client = $this->oauth->registerClient(
                (string) $request->input('client_name', ''),
                array_values($request->input('redirect_uris')),
            );
        } catch (InvalidArgumentException $e) {
            return $this->oauthError('invalid_redirect_uri', $e->getMessage(), 400);
        }

        return response()->json([
            'client_id' => $client->client_id,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'client_id_issued_at' => $client->created_at?->timestamp,
        ], 201);
    }

    public function show(Request $request): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        [$client, $error] = $this->validateAuthorizeRequest($request->all());

        $agencyIds = $user->agencies()->pluck('agencies.id');
        $sites = Site::query()
            ->where(fn (Builder $q) => $q->where('user_id', $user->id)->orWhereIn('agency_id', $agencyIds))
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        if ($client instanceof McpClient) {
            $request->attributes->set('csp_form_action', $this->redirectSource((string) $request->input('redirect_uri')));
        }

        $requested = $this->oauth->normaliseScopes(explode(' ', (string) $request->input('scope', McpGrant::SCOPE_READ)));

        return view('mcp.authorize', [
            'client' => $client,
            'error' => $error,
            'params' => $request->only(['client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource']),
            'redirectHost' => $client ? $this->redirectLabel((string) $request->input('redirect_uri')) : null,
            'sites' => $sites,
            'requestedScopes' => $requested,
        ]);
    }

    public function decide(Request $request): RedirectResponse|View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        [$client, $error] = $this->validateAuthorizeRequest($request->all());
        if (! $client instanceof McpClient) {
            return $this->show($request);
        }

        $validated = $request->validate([
            'decision' => ['required', 'in:approve,deny'],
            'scopes' => ['nullable', 'array'],
            'scopes.*' => ['string', 'in:' . implode(',', McpGrant::SCOPES)],
            'site_mode' => ['nullable', 'in:all,selected'],
            'site_ids' => ['nullable', 'array'],
            'site_ids.*' => ['integer'],
            'allow_production' => ['nullable', 'boolean'],
        ]);

        $redirectUri = (string) $request->input('redirect_uri');
        $state = $request->input('state');

        if ($validated['decision'] === 'deny') {
            return redirect()->away($this->withQuery($redirectUri, array_filter([
                'error' => 'access_denied',
                'state' => $state,
            ], fn ($v) => $v !== null)));
        }

        $siteIds = null;
        if (($validated['site_mode'] ?? 'all') === 'selected') {
            $agencyIds = $user->agencies()->pluck('agencies.id');
            $siteIds = Site::query()
                ->where(fn (Builder $q) => $q->where('user_id', $user->id)->orWhereIn('agency_id', $agencyIds))
                ->whereIn('id', $validated['site_ids'] ?? [])
                ->pluck('id')
                ->all();

            if ($siteIds === []) {
                return back()->withInput()->withErrors(['site_ids' => 'Pick at least one site, or allow all your sites.']);
            }
        }

        $code = $this->oauth->issueCode(
            $user,
            $client,
            $redirectUri,
            (string) $request->input('code_challenge'),
            $validated['scopes'] ?? [McpGrant::SCOPE_READ],
            $siteIds,
            (bool) ($validated['allow_production'] ?? false),
        );

        return redirect()->away($this->withQuery($redirectUri, array_filter([
            'code' => $code,
            'state' => $state,
            'iss' => url('/'),
        ], fn ($v) => $v !== null)));
    }

    public function token(Request $request): JsonResponse
    {
        $grantType = (string) $request->input('grant_type');
        $clientId = (string) $request->input('client_id');

        $result = match ($grantType) {
            'authorization_code' => $this->oauth->exchangeCode(
                (string) $request->input('code'),
                $clientId,
                (string) $request->input('redirect_uri'),
                (string) $request->input('code_verifier'),
            ),
            'refresh_token' => $this->oauth->refresh((string) $request->input('refresh_token'), $clientId),
            default => false,
        };

        if ($result === false) {
            return $this->oauthError('unsupported_grant_type', 'Use authorization_code or refresh_token.', 400);
        }

        if ($result === null) {
            return $this->oauthError('invalid_grant', 'The code or refresh token is invalid, expired or already used.', 400);
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: McpClient|null, 1: string|null}
     */
    private function validateAuthorizeRequest(array $params): array
    {
        $client = McpClient::where('client_id', (string) ($params['client_id'] ?? ''))->first();
        if (! $client instanceof McpClient) {
            return [null, 'This AI client is not registered with Lifna. Try connecting again from the app.'];
        }

        // Never redirect to an unregistered URI: that would turn this page into an open redirect.
        if (! $client->allowsRedirect((string) ($params['redirect_uri'] ?? ''))) {
            return [null, 'The return address does not match what this AI client registered.'];
        }

        if (($params['response_type'] ?? 'code') !== 'code') {
            return [null, 'Only the authorization code flow is supported.'];
        }

        if (($params['code_challenge_method'] ?? '') !== 'S256' || ! preg_match('/^[A-Za-z0-9\-_]{43,128}$/', (string) ($params['code_challenge'] ?? ''))) {
            return [null, 'This client did not send a valid PKCE challenge (S256 is required).'];
        }

        return [$client, null];
    }

    private function redirectSource(string $uri): string
    {
        $parts = parse_url($uri);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (! isset($parts['host'])) {
            return $scheme . ':';
        }

        return $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private function redirectLabel(string $uri): string
    {
        $parts = parse_url($uri);

        return isset($parts['host']) ? $parts['host'] : ($parts['scheme'] ?? $uri) . '://';
    }

    /**
     * @param  array<string, string>  $query
     */
    private function withQuery(string $uri, array $query): string
    {
        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($query);
    }

    private function oauthError(string $error, string $description, int $status): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], $status);
    }
}
