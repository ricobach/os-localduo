# LocalDuo theme-based login progress

## Integration

OPNsense 26.7's login form loads the selected theme's `build/js/theme.js` through `get_themed_filename('/js/theme.js', true)`. LocalDuo uses that theme asset to load `/ui/js/localduo-login.js`.

## Manual theme management

The LocalDuo authentication server editor lists eligible installed source themes and shows the active Web GUI theme. Administrators may create a separate `<source>-localduo` theme, activate it, or restore the original theme. Creating a copy never switches the active theme automatically.

`ThemeManager.php` validates the source theme, rejects unexpected symlinks, preserves the original theme and stores source metadata in the managed copy. Theme actions run through privileged OPNsense configd commands and require full administrator access.

The login overlay indicates that the sign-in request is being processed, not that the password has been accepted. Always keep console access or a separate administrator session while testing changes to login presentation.

## Authentication identity

The OPNsense login username is submitted unchanged to the Duo Auth API; each user therefore needs the same username in OPNsense and Duo. This is separate from the theme-management functionality.
