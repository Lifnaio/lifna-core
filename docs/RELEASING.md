# Releasing Lifna Cloud

Merging to `main` does not change cloud.lifna.io. Publishing a GitHub Release does, and only the release managers, GitHub users `c-archer` and `chris-archer-whisky`, can publish one. Each release then waits for `c-archer` to approve it. People who host Lifna themselves can use the releases, but not the deploy part of this page.

Lifna Pilot is released the same way, but by `c-archer` only.

## Make a release

1. Open [Draft a new release](https://github.com/lifnaio/lifna-core/releases/new), signed in as `c-archer` or `chris-archer-whisky`. Any other account is refused.
2. Type a new tag, such as `v1.2.0`, with `main` as the target.
3. Press **Generate release notes**. They list every pull request merged since the last release. Say at the top if people who host Lifna themselves must do anything, such as set a new environment variable or upgrade their Pods first.
4. Press **Publish release**. The **Deploy** workflow checks that the tag is on `main` and that CI passed there for that commit. It doesn't run the tests again. If CI is still running, wait for it and re-run the workflow.
5. Open the run under Actions, signed in as `c-archer`, press **Review deployments** and approve `production`. Laravel Cloud then builds that exact commit. The workflow only reports that Laravel Cloud accepted it, so watch the build there.

A release marked as a pre-release is not deployed.

### What a release doesn't cover

- **Drupal runner images.** A change to `docker/drupal-runner/` is published when it merges to `main`, and the nightly rollout moves customers' sites onto it. Merging one is releasing it.
- **The Pod agent.** It has its own releases in [lifna-pod](https://github.com/lifnaio/lifna-pod/blob/main/docs/releasing.md), and servers upgrade to them by themselves.

### Version numbers

`vMAJOR.MINOR.PATCH`, starting at `v1.0.0`. Raise PATCH for fixes, MINOR for features, and MAJOR when people who host Lifna themselves must change something by hand.

### Urgent fixes

Merge the fix to `main` and release it as the next PATCH version. Laravel Cloud only deploys commits on `main`, so the release also carries anything else merged since the last one.

## Redeploy or roll back

Under **Actions › Deploy › Run workflow**, choose the release's tag instead of `main`, run it and approve it. An older tag puts the older code back. It does not undo database migrations, so check that the older code works with the current tables first.

Use this after changing an environment variable as well. The **Deploy** button in Laravel Cloud deploys the latest commit on `main`, released or not.

## Settings this relies on

The workflow can't enforce these by itself. Set them once, in this order. Until **Push to deploy** is turned off at the end, merging to `main` keeps deploying.

### GitHub

1. **Settings › Environments**, `production` (create it if it isn't there):
   - Required reviewers: `c-archer` only. Leave **Prevent self-review** off, so `c-archer` can also approve a release they published. Coding agents work through `chris-archer-whisky`, so making it a reviewer would let an agent approve its own release.
   - Untick **Allow administrators to bypass configured protection rules**.
   - Deployment branches and tags: **Selected branches and tags**, with one *tag* rule, `v*`.
   - Environment secret `LARAVEL_CLOUD_DEPLOY_HOOK`: turn **Deploy hook** on under **Settings › Deployments** in Laravel Cloud and copy its URL. Never add it as a repository or organisation secret, where any workflow could read it.
2. **Settings › Rules › Rulesets › New ruleset › Import a ruleset**, once for each file in `.github/rulesets/`:
   - `main.json`: changes to `main` need a pull request and passing checks, with no exceptions, and nobody can force-push or delete it.
   - `release-tags.json`: only `c-archer` and `chris-archer-whisky` can create, move or delete `v*` tags.

   GitHub does not read these files by itself. After changing one, import it again and delete the old ruleset.
3. **Settings › General › Releases**: turn on release immutability, so a published release and its tag can't be changed.
4. **Settings › Actions › General › Workflow permissions**: read repository contents only, and don't let Actions approve pull requests.
5. **Settings › Collaborators and teams**, and the organisation's owners: an admin can change every setting above. Keep `c-archer` as the only admin, and give other people and any account used by coding agents Write at most.

### Laravel Cloud

1. Publish and approve a first release, and check that Laravel Cloud deploys it.
2. On the production environment, **Settings › Deployments**: turn **Push to deploy** off. Anyone with the deploy hook's URL can deploy any commit on `main`; refresh it there if it leaks.
3. **Settings › Access**: Admins, Managers and Developers can all deploy from the dashboard, whatever GitHub says. Nobody else should have one of those roles.
4. Remove API tokens that aren't in use, since a token may be able to deploy too.
