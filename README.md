VereinOnline user authentication
============================


**Authenticate user login against the [VereinOnline](https://vereinonline.org/) API with automatic user data synchronization.**

Passwords are not stored locally; authentication always happens against the
remote server. User data (display name, email, profile photos) is automatically
synchronized from VereinOnline on login and optionally via nightly background jobs.

User information is stored in the database table `user_vo`. When
modifying the `user_backends` configuration, you need to update the database
table's `backend` field, or your users will lose their configured display name.

If something does not work, check the log file at
`nextcloud/data/nextcloud.log`.

**⚠⚠ Warning:** If you are using more than one backend or especially one backend
more often than once, make sure that you still have resp. get unique `uid`s in
the database. ⚠⚠

> *Note:* The implementation and documentation is derived from the [External
User Authentication plugin](https://github.com/nextcloud/user_external).

## Configuration

### API Configuration

Configure the plugin via the admin interface at **Settings** → **Administration** → **User VO**. Provide your VereinOnline API URL, username, and password.

Alternatively, add this to your `config.php`:

```php
'user_backends' => array(
    array(
        'class' => '\OCA\UserVO\UserVOAuth',
        'arguments' => array(
            'https://vereinonline.org/YOUR_ORGANIZATION', // API URL
            'API_USERNAME',                                // API username
            'API_PASSWORD',                                // API password
        ),
    ),
),
```

**Note:** Settings in `config.php` take precedence over admin interface settings. The admin interface shows which configuration is active and allows testing the connection.

### User Data Synchronization

The admin interface provides control over user data synchronization:

**What Gets Synchronized:**
- **Display name** (firstname + lastname) - always enabled
- **Email address** - enabled by default, can be disabled
- **Profile photo** - disabled by default, can be enabled
- Synchronization happens automatically on every login

**Sync Options:**
Configure which data to sync in the admin interface:
- **Email sync** (enabled by default): Synchronize email addresses from VereinOnline
- **Photo sync** (disabled by default): Synchronize profile pictures from VereinOnline
- Display name sync is always enabled

**Nightly Sync:**
- **Disabled by default** - enable via checkbox in admin interface
- Runs automatically every 24 hours when enabled
- Shows status: last run time, success/failed, sync summary
- Useful for keeping user data up-to-date without requiring login

**Manual Sync:**
- **View Users**: See current Nextcloud user data and photo status
- **Preview VO**: See VereinOnline data without making changes
- **Sync from VO**: Trigger immediate sync for all users
- **Sync Selected Users**: Sync only selected users from the results table
- View detailed sync results with photo sync error reporting

**Important:** VereinOnline is the source of truth. Manual changes to user data in Nextcloud will be overwritten on next sync.

### Pre-provision User Accounts

Before users log in for the first time, administrators can search for and create their Nextcloud accounts:

**How to Use:**
1. Navigate to **Settings** → **Administration** → **User VO**
2. Scroll to the **Pre-provision User Accounts** section
3. Enter a name (or leave empty to see all users) and click **Search**
4. Select users from the search results
5. Click **Create Selected Accounts** or use the individual **Create Account** button

**What Happens:**
- Account is created with the VereinOnline username (lowercase)
- User data is immediately synchronized (display name, email, photo if enabled)
- User can log in immediately with their VereinOnline credentials
- No additional setup needed - account is fully configured

**Search Features:**
- Partial name matching (e.g., "Schmidt" finds "Max Schmidt", "Anna Schmidtke")
- Shows VO user data: name, username, email, user ID
- Indicates account status: "Not created" or "Account exists"
- Only shows users with login credentials (passive members are excluded)

### Usage Statistics

The **Usage Statistics** section shows how many VereinOnline members were active in the last 24 hours, 7 days and 30 days, and which apps, operating systems and browsers they use. The numbers come from Nextcloud's own login data.

- The same numbers are saved once per day (**enabled by default**, can be disabled) and can be downloaded as a CSV file with one row per day. They are taken shortly after midnight (UTC), and the date is the day that just ended. A day is left out if Nextcloud's background jobs don't run within 2 hours after midnight (UTC), so set them to **Cron**. With AJAX or Webcron, days can be missing. Only totals are saved, no names or device details.
- **Show Client Names** lists the clients of the last 30 days and how each one is counted, to spot apps in the wrong row. Only program names are shown, not whose they are, and nothing from this list is saved. Names typed by members are hidden, unless they look like a program with a version (`Evas-Handy/2.0`).
- An app syncing in the background counts as active.
- Nextcloud deletes browser sessions on logout or after 1 to 15 days without use, so the real browser and system numbers are higher, mostly over 7 and 30 days. The overall number of active members also uses each member's last login, so it is closer, but it can still be slightly too low: a member who logs in on Monday, stays logged in and logs out on Friday counts as last active on Monday. Members who are only known by their last login are in the **Unknown** rows for app and system: they have logged out, their browser session has expired, or they use a client that sends the account password each time.
- Phone apps connected with Nextcloud's QR code login may be counted in a row of their own, because Nextcloud 33 doesn't record which app or system it was by default. Nextcloud 34 does.
- Creating an app password or QR code counts as activity, even if no app ever uses it.
- App passwords created or renamed by hand, and less common apps, count as "other".

### Upgrading from v0.2.2

When upgrading to v0.3.0, the first sync automatically populates VO user IDs for existing users. No user action is required - users don't need to log in again after the upgrade.
