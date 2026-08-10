# Community calendar build

This directory is published from the
`community/calendar-itip-fixes` branch of:

https://github.com/mmonterroca/roundcubemail-plugins-kolab

Canonical upstream:

https://git.kolab.org/source/roundcubemail-plugins-kolab/

The community build contains production-tested iTIP import, recurring
exception, time-zone matching, sequence persistence, cancellation, and
free/busy fallback fixes. It does not send an RSVP when an invitation is
automatically added as pending.

Enable automatic iTIP handling explicitly:

```php
$config['calendar_itip_autoimport_pending'] = true;
```

The `master` branch remains an unmodified upstream mirror. Please propose
general fixes to Kolab as well as to this community fork whenever possible.
