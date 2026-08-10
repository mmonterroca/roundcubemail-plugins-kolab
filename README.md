# Roundcube Kolab plugins — community fork

This repository is a community-maintained fork of the Kolab Roundcube
plugins. It is not an official Kolab repository.

The canonical upstream is:

https://git.kolab.org/source/roundcubemail-plugins-kolab/

## Branches

- `master` mirrors Kolab's upstream `master` without local changes.
- `community/calendar-itip-fixes` carries the maintained calendar fixes.
- `calendar-community` is generated from `plugins/calendar` and can be
  installed as the `kolab/calendar` Composer package.

Community releases use versions such as `3.6.1-community.1`. Upstream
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
