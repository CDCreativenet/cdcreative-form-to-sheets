# CD Creative Form to Sheets — Google setup

Author: CD Creative · CD Creative · https://cdcreative.net

## What you need

- Gravity Forms on the WordPress site
- A Google account (personal or Workspace)
- Permission to create a Google Cloud project

## 1. Google Cloud project

1. https://console.cloud.google.com
2. Create a project (any name)
3. APIs & Services → Library → enable **Google Sheets API** and **Google Drive API**

## 2. Service account

1. APIs & Services → Credentials → Create credentials → Service account
2. Name it something like `form-to-sheets`
3. Open the account → Keys → Add key → JSON
4. Store that file privately. If it leaks, delete the key in Cloud Console.

The JSON contains `client_email` ending in `iam.gserviceaccount.com`.

## 3. WordPress

WP Admin → **Form to Sheets** → paste the entire JSON → **Save & test connection**.
You should see “Connected as …”

## 4. Share the spreadsheet(s)

Create the Google Sheet(s) first.

Share each file with the service account email as **Editor**.
Uncheck “Notify people”.

Until you share, the spreadsheet dropdown stays empty.

## 5. Pick a destination mode

**Per form (default)**  
Each Gravity Form → its own spreadsheet → tab `GF Entries` (or whatever you type).

**Shared workbook**  
All enabled forms → one spreadsheet → one tab per form (tab name defaults to the form title).

Check **On** only for forms that should sync.

## 6. First write

**Push now** or **Add missing rows** for one form.

Then submit a test entry and confirm the row on the sheet.

## 7. Quiet sites

WordPress cron only runs when someone visits the site. On low-traffic sites add a host cron every 5 minutes:

```
wget -q -O - "https://YOURDOMAIN.com/wp-cron.php?doing_wp_cron" >/dev/null 2>&1
```

Optional in `wp-config.php`:

```php
define( 'DISABLE_WP_CRON', true );
```

## Privacy note

Entries (names, emails, phones, IPs, whatever your form collects) are copied to Google under **your** Google account. You are the data controller. See DISCLAIMER.txt.
