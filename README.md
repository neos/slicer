# slicer

_Some code to keep read-only package repositories updated._

This is inspired by https://github.com/dflydev/dflydev-git-subsplit-github-webhook, thanks!

It uses `git-filter-repo` (and expects it in the path!).

## Configuration

See `config.json`.

The `allowedRefsPattern` can be given per project. If it does not match an incoming `ref`
in the payload, processing of the split is skipped.

The `expectedToolVersions` map (top level) pins the toolchain used for splitting:
`git-filter-repo` must match exactly, `git` may use a trailing `.x` as wildcard for
the last version segment (e.g. `2.39.x`). If the installed versions do not match,
the run is aborted before anything is split or pushed. This is deliberate:
`git-filter-repo` does not produce identical commit hashes across versions, and
published Packagist versions are immutable, so a toolchain change must never
happen silently. After an intentional upgrade, verify that existing tags on the
split repositories still recompute to the same hashes before updating the
configured versions.

Pushes are incremental: refs that already exist on the target repository with
the same hash are skipped, new tags are pushed without `--force`, and an
existing tag whose recomputed hash differs aborts the run.

## Setting up Jenkins

* Create parameterized job
* Have it clone slicer
* Add a string parameter called "payload"
* Add a shell build step running `php slicer.php "${payload}"`

## Manual invocation

Use a payload like `{"ref":"…","repository":{"clone_url":"https://github.com/…"}}`
and replace `ref` and `clone_url` values as needed:

`php slicer.php '{"ref":"refs/heads/8.2","repository":{"clone_url":"https://github.com/neos/flow-development-collection.git"}}'`

To split a tag, just use

`php slicer.php '{"ref":"refs/tags/1.2.3","repository":{"clone_url":"https://github.com/…"}}'`
