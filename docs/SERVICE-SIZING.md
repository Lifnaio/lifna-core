# Sizing databases and caches with the server

`EnvironmentMemoryService` shares a Pod's spare memory between its live sites. With `LIFNA_POD_SIZE_SERVICES_ON` set, a site's MariaDB and Valkey get part of that share too. Without it, only the web server does.

## How memory is split

1. Set aside 1 GB for the system, 768 MB for each site's MariaDB and Valkey, the standard cap (`LIFNA_POD_ENVIRONMENT_MEMORY`) for every environment, and any Meilisearch and RabbitMQ limits.
2. Divide what is left equally between the live environments. No site's choice changes this step.
3. Split each site's share by its preset (**Settings › Runtime › Memory and CPU**):

| Preset | MariaDB | Valkey | Web server | Database CPU weight, alone on the server |
| --- | --- | --- | --- | --- |
| Balanced | 40% | 10% | the rest | 2048 |
| Database-heavy | 65% | 10% | the rest | 4096 |
| Traffic-heavy | 20% | 10% | the rest | 1024 |

Every other container has a CPU weight of 1024. Weights only matter when the CPU is full. On a server with several sites every database gets 2048 whatever its preset, because a weight counts against the whole server.

A server with nothing left after step 1 gives every site the standard sizes: 128 MB for MariaDB's buffer pool (its own default) and 256 MB for Valkey.

MariaDB's buffer pool and Valkey are told 80% of their part, to leave room for connections and fragmentation. MariaDB has no hard cap, so it is never killed for going over.

A full Valkey drops the least used keys that have an expiry (`volatile-lfu`). Cache tag counters and queues have none, so they stay.

## Turning it on

1. Release lifna-pod with `site.resources@1` and let the Pods upgrade.
2. Set `LIFNA_POD_SIZE_SERVICES_ON` to the staging Pod's slug. `lifna:sync-environment-memory` applies it within five minutes. Nothing restarts.
3. Check the staging sites, and their **Usage** pages.
4. Add production Pods one at a time (slugs separated by commas), then use `all`.

Web servers' limits come down first, because they held all the spare memory. If a site is using too much for its new limit, nothing is raised on that server and Lifna tries again five minutes later. The log says which site (`Could not change a site's memory cap`).

To turn it off, empty the variable. The next sync puts databases back to 128 MB and the normal CPU weight, and gives the memory back to web servers. Valkey keeps a 256 MB limit.
