# Roundcube Kolab plugins — community fork

This repository is a community-maintained fork of the Kolab Roundcube
plugins. It is not an official Kolab repository.

The canonical upstream is:

https://git.kolab.org/source/roundcubemail-plugins-kolab/

## Branches

- `master` mirrors Kolab's upstream `master` without local changes.
- `community/calendar-3.6` carries the production calendar fixes on top of
  Kolab's official 3.6.1 tag.
- `community/calendar-itip-fixes` follows current upstream development for
  compatibility testing.
- `calendar-community-3.6` is generated from `plugins/calendar` and can be
  installed as the `kolab/calendar` Composer package.

Stable community releases use a fourth numeric component, such as `3.6.1.2`,
so Composer can distinguish them from Kolab releases. Upstream
changes should be fetched from the `upstream` remote and incorporated before
cutting a new community release.

## Current maintenance scope

The community calendar branch adds:

- a safe `busy` fallback for missing or unknown iTIP free/busy values;
- optional automatic import of incoming iTIP requests as pending;
- correct matching of recurring-instance updates across time zones;
- persistence and comparison of recurrence exception sequence/change data;
- automatic handling of single-occurrence cancellation messages.

Changes are kept focused so they can still be submitted back to Kolab.
Upstream licensing and copyright notices remain applicable.

## Updating from Kolab

A clone of this GitHub repository does not automatically include the external
upstream remote. Add it once, then fast-forward the clean mirror branch:

```bash
git remote add upstream https://git.kolab.org/source/roundcubemail-plugins-kolab.git
git fetch upstream --tags
git switch master
git merge --ff-only upstream/master
git push origin master
```

Production changes belong on a `community/*` branch based on an official
Kolab tag. Keep `master` clean. To publish the calendar package, split its
subdirectory into a package-root branch and tag that split commit with a
Composer-compatible numeric version:

```bash
git subtree split --prefix=plugins/calendar \
  --branch calendar-community-3.6 community/calendar-3.6
git tag -a 3.6.1.2 calendar-community-3.6
git push origin community/calendar-3.6 calendar-community-3.6 3.6.1.2
```

Run PHP syntax checks and downstream calendar synchronization tests before
publishing a new tag. Never apply the historical patch files on top of a
community release: their changes are already included.
