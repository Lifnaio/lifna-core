# Contributing to Lifna

Bug reports, ideas and pull requests are welcome.

- **Something is broken, or you have an idea:** open an [issue](https://github.com/lifnaio/lifna-core/issues). For anything bigger than a small fix, agree the approach there before you write code.
- **A security problem:** don't open an issue. Follow [SECURITY.md](SECURITY.md).
- **Help with a site hosted on Lifna Cloud:** use the support link in your dashboard. Issues are public, so never put customer names, domains, logs or keys in one.

## Pull requests

1. Fork the repository, and branch from `main`.
2. Set up the project with DDEV as the [README](README.md#local-setup) describes.
3. Keep the change to one thing, and add or update tests for it.
4. Run `ddev composer check`, which runs the coding standards and the tests.
5. Open the pull request against `main` and say what changes for the people using it.

The maintainer reviews and merges pull requests. Merging doesn't put a change live: the maintainer releases Lifna Cloud separately, as [docs/RELEASING.md](docs/RELEASING.md) describes.

By contributing you agree that your work is licensed under the [Apache License 2.0](LICENSE).
