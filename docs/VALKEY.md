# Moving site caches from Redis to Valkey

`LIFNA_REDIS_IMAGE` now defaults to `valkey/valkey:9-alpine`. Redis 7.4 and later are under
licences that restrict hosted services; Valkey is the BSD-licensed fork and speaks the same
protocol, so the Drupal redis module, phpredis, `lifna.settings.php` and the per-site password
are unchanged. The sidecar holds only cache data (no volume), so a swap costs a cold cache.

## Order: Pod agent first, then Core

1. **Release lifna-pod with lifnaio/lifna-pod#18** and tag it.
2. **Upgrade every Pod agent** and check: `php artisan lifna:pod-list` lists each Pod and its
   agent. With `LIFNA_POD_AUTO_UPGRADE=true` Pods move to `LIFNA_POD_AGENT_VERSION` by
   themselves; otherwise run `php artisan lifna:upgrade-pod-agents`.
3. **Then deploy Core** with this change. Leave `LIFNA_REDIS_IMAGE` unset to take the default,
   or set it to a digest (`valkey/valkey@sha256:…`) to pin it.

Why that order: an old agent only checks the password label, so it never moves an existing
sidecar, and it starts new ones with `redis-server` (Valkey images alias it) with no pull check,
health check or rollback. Deploying Core first is not harmful, but the safe swap below only
exists in the new agent.

## What happens to an existing sidecar

On the next `environment.ensure` or `environment.start` (any deploy, start or wake), the new
agent sees `lifna.redis_image` differs from what Core sent and:

1. pulls the new image and checks it is built for the host's platform. A registry outage or a
   bad reference keeps the current sidecar running and logs a warning; the next ensure retries;
2. stops the current sidecar and renames it `lifna-{site}-redis--prev`;
3. starts the new one under the old name with `--pull=never`;
4. waits up to 30 seconds for an authenticated `PING` (`REDISCLI_AUTH`, so the password stays
   out of argv);
5. on success removes `--prev`; on a failed start or health check removes the new container,
   renames `--prev` back and starts it, and the job fails with the reason.

An agent killed half way leaves `--prev`; the next ensure puts it back if the main sidecar is
missing, or removes it if the main one exists.

Sites on the old shared host (not on a Pod) take the same steps in
`RealSiteProvisioningService::secureRedisSidecar()`, but only when a sidecar is created or
recreated: a sidecar that already has a password stays on Redis until it is next recreated.

## Checks done

- Pod unit tests for pull order, registry down (with and without a cached image), start failure,
  failed health check, interrupted swap; a real-Docker test
  (`LIFNA_DOCKER_INTEGRATION=1 go test -tags integration -run IntegrationCacheSidecar ./internal/ops/`)
  moves `redis:7-alpine` to `valkey/valkey:9-alpine`, refuses an unpullable image and rolls back
  an image that never answers.
- Core: `RedisSidecarSecurityTest` covers the same failures on the old shared host.
- Drupal: `scripts/check-cache-server.php host:port` runs the phpredis calls the Drupal redis
  module's cache, lock, flood and queue backends make (HMSET/HGETALL pipelines, INCRBY/MGET tag
  checksums, SET NX PX + EVAL lock release, sorted sets, RPOPLPUSH, SCAN/UNLINK) and checks
  unauthenticated access is refused. It passes on Valkey 9.2.2 and Redis 7 with phpredis 5.3.7.
  The runner ships phpredis 6.3.0; run the script in a runner container on a preview Pod before
  the production rollout (`docker exec -i -e REDIS_PASSWORD=… lifna-{site}-{env} php -- lifna-{site}-redis:6379 < scripts/check-cache-server.php`), then load a few pages and run `drush cr`.

## Rolling back

Set `LIFNA_REDIS_IMAGE=redis:7-alpine` and deploy Core. Each sidecar swaps back on its next
ensure, with the same pull, health check and rollback steps.
