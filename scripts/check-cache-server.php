<?php

// Exercises the phpredis calls the Drupal redis module (8.x-1.x PhpRedis client, cache, lock,
// flood, queue and tag checksum backends) makes, against whatever server is on $argv[1].
// Every key starts with lifna-check: and is removed at the end, so it is safe on a live cache.
// Usage: REDIS_PASSWORD=… php scripts/check-cache-server.php host:port
[$host, $port] = explode(':', $argv[1]);
$r = new Redis;
$r->connect($host, (int) $port, 2.0);
$ok = function (string $what, bool $cond): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (! $cond) {
        exit(1);
    }
};
$anon = new Redis;
$anon->connect($host, (int) $port);
try {
    $anon->get('x');
    $ok('unauthenticated access refused', false);
} catch (RedisException $e) {
    $ok('unauthenticated access refused (' . $e->getMessage() . ')', str_contains($e->getMessage(), 'NOAUTH'));
}
$ok('AUTH', $r->auth(getenv('REDIS_PASSWORD') ?: '0123456789abcdef0123'));
$ok('SELECT', $r->select(0));
$info = $r->info('server');
$ok('INFO reports ' . ($info['valkey_version'] ?? $info['redis_version']), isset($info['redis_version']));
$prefix = 'lifna-check:drupal.redis.11.0.0.abc:cache_render:';
// Cache backend set(): HMSET + EXPIRE in a MULTI pipeline.
$r->multi(Redis::PIPELINE)->hMSet($prefix . 'cid', ['data' => serialize(['a' => 1]), 'created' => microtime(true), 'expire' => -1, 'tags' => 'node:1 rendered', 'checksum' => '3', 'serialized' => 1])->expire($prefix . 'cid', 86400)->exec();
$h = $r->hGetAll($prefix . 'cid');
$ok('HMSET/HGETALL round trip', unserialize($h['data']) === ['a' => 1]);
// getMultiple(): pipelined HGETALLs.
$res = $r->multi(Redis::PIPELINE)->hGetAll($prefix . 'cid')->hGetAll($prefix . 'missing')->exec();
$ok('pipelined HGETALL', count($res) === 2 && $res[1] === []);
// Tag checksums: INCRBY / MGET.
$r->incrBy('lifna-check:tags:node:1', 1);
$ok('INCRBY + MGET checksums', $r->mget(['lifna-check:tags:node:1', 'lifna-check:tags:rendered']) === ['1', false]);
// deleteAll / invalidateAll: timestamps with SET and GET.
$ok('SET/GET', $r->set($prefix . '_redis_last_delete_all', '1734777600.123') && $r->get($prefix . '_redis_last_delete_all') === '1734777600.123');
// Lock backend: SET NX PX, then release with an EVAL compare-and-delete script.
$ok('SET NX PX acquires', $r->set('lifna-check:lock:cron', 'id1', ['nx', 'px' => 30000]) === true);
$ok('SET NX PX refuses a held lock', $r->set('lifna-check:lock:cron', 'id2', ['nx', 'px' => 30000]) === false);
$ok('EVAL release', $r->eval("if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end", ['lifna-check:lock:cron', 'id1'], 1) === 1);
// Flood backend: sorted sets.
$r->zAdd('lifna-check:flood:user.login', microtime(true), 'ip1');
$ok('ZADD/ZCOUNT/ZREMRANGEBYSCORE', $r->zCount('lifna-check:flood:user.login', 0, '+inf') === 1 && $r->zRemRangeByScore('lifna-check:flood:user.login', 0, microtime(true) + 1) === 1);
// Queue backend: lists + hash.
$r->lPush('lifna-check:queue:q', 'item1');
$ok('RPOPLPUSH queue claim', $r->rpoplpush('lifna-check:queue:q', 'lifna-check:queue:q:claimed') === 'item1');
// Prefix wipe uses SCAN + UNLINK/DEL.
$it = null;
$keys = [];
while ($batch = $r->scan($it, $prefix . '*', 100)) {
    $keys = array_merge($keys, $batch);
}
$ok('SCAN by prefix', in_array($prefix . 'cid', $keys, true));
$ok('UNLINK', $r->unlink($keys) >= 1);
$ok('igbinary/serializer option', $r->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP));
$r->del(['lifna-check:tags:node:1', 'lifna-check:flood:user.login', 'lifna-check:queue:q', 'lifna-check:queue:q:claimed', 'lifna-check:lock:cron']);
echo "all calls passed\n";
