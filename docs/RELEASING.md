# Releasing Lifna Cloud

Merging to `main` and releasing are separate steps. A release is a version tag with notes, and only the maintainer can put one live.

## Release a version

1. Check that CI has passed on `main`.
2. Open **Releases › Draft a new release**. Create a tag such as `v1.2.0` on `main`, press **Generate release notes**, tidy them up and publish.
3. CI runs on the tagged commit. The **Deploy to Lifna Cloud** job then waits for approval.
4. Open the run, press **Review deployments** and approve `lifna-cloud`. The job asks the host to build and deploy exactly that commit. The job only starts the deploy, so watch it finish in the hosting dashboard.

A pre-release runs CI but never deploys.

Use the middle number for new features (`v1.2.0`), the last for fixes only (`v1.2.1`) and the first when people who host Lifna themselves must do something before upgrading (`v2.0.0`). Say what they must do at the top of the notes, including a newer Pod agent if the release needs one.

## Urgent fixes

Merge the fix to `main` and release it as the next patch version. The host only deploys commits that are on `main`, so the release also carries anything else merged since the last one.

## Go back to an earlier version

Run **CI and deploy production** from the Actions tab with **Use workflow from** set to the earlier tag, then approve it. The hosting dashboard can also roll back to the deployment before the current one, which is faster because nothing is rebuilt.

Neither undoes database migrations. Check what the newer release migrated before going back.

## One-time setup

Do these in order. Until the last step, merging to `main` keeps deploying as it does today.

1. In the hosting dashboard, open the production environment's **Settings › Deployments**, turn on **Deploy hook** and copy its URL.
2. On GitHub, open **Settings › Environments**, create `lifna-cloud`, and set:
   - **Required reviewers**: the maintainer only. Leave **Prevent self-review** off, or the maintainer can't approve their own release.
   - **Allow administrators to bypass configured protection rules**: off.
   - **Deployment branches and tags**: selected tags, `v*`.
   - An environment secret `LIFNA_CLOUD_DEPLOY_HOOK` with the URL from step 1. Don't add it as a repository secret, where every workflow could read it.
3. Under **Settings › Rules › Rulesets**, add a tag ruleset for `v*` that restricts creations, updates and deletions, with only **Repository admin** allowed to bypass it.
4. Add a branch ruleset for the default branch: require a pull request, require the checks `Test application`, `Build Drupal runner` and `Verify shell broker Docker access`, block force pushes and restrict deletions.
5. Publish a release and approve it. Check that the host deploys the tagged commit.
6. Turn off **Push to deploy** in the hosting dashboard. From here only an approved release goes live.

Anyone with access to the hosting dashboard who may create deployments can still deploy from there, so keep that to the maintainer too.
