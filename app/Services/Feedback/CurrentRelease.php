<?php

declare(strict_types=1);

namespace App\Services\Feedback;

/**
 * Which release this install runs: the version the deploy wrote down, or the release made from the commit it was built from.
 *
 * @phpstan-import-type Release from FeedbackRepository
 */
class CurrentRelease
{
    public function __construct(private readonly FeedbackRepository $repository) {}

    /** The release's tag, such as v1.2.0, or null when it can't be told. May ask GitHub, so only for pages about releases. */
    public function tag(): ?string
    {
        return $this->version() ?? $this->builtFrom($this->repository->releases());
    }

    /** The same, but only from what is already kept: for the menu on every page, which must never wait for GitHub. */
    public function keptTag(): ?string
    {
        return $this->version() ?? $this->builtFrom($this->repository->keptReleases());
    }

    /** Whether the releases could be read. Without them, a missing tag doesn't mean the build isn't a release. */
    public function checked(): bool
    {
        return $this->repository->releases() !== null;
    }

    /** The commit in the short form GitHub shows. */
    public function shortCommit(): ?string
    {
        $commit = $this->commit();

        return $commit === null ? null : substr($commit, 0, 7);
    }

    /**
     * Published releases, newest first.
     *
     * @return list<array{tag: string, notes: string, url: string, published_at: string, commit: ?string, current: bool}>
     */
    public function history(int $limit = 5): array
    {
        $tag = $this->tag();
        $history = [];
        foreach ($this->repository->releases() ?? [] as $index => $release) {
            $current = $tag !== null && ltrim($release['tag'], 'v') === ltrim($tag, 'v');
            // An older release that is still running must not drop off the end of the list.
            if ($index < $limit || $current) {
                $history[] = [...$release, 'current' => $current];
            }
        }

        return $history;
    }

    /** @param list<Release>|null $releases */
    private function builtFrom(?array $releases): ?string
    {
        $commit = $this->commit();
        foreach ($releases ?? [] as $release) {
            if ($commit !== null && $release['commit'] === $commit) {
                return $release['tag'];
            }
        }

        return null;
    }

    private function version(): ?string
    {
        $version = config('lifna.app_version');

        return is_string($version) && $version !== '' ? $version : null;
    }

    private function commit(): ?string
    {
        $commit = config('lifna.app_commit');

        return is_string($commit) && $commit !== '' ? $commit : null;
    }
}
