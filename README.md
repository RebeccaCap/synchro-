# SynCHRO

Website for the SynCHRO CHRO forum (synchroforum.eu). React (Create React App) +
Tailwind, with a small PHP backend for presentation materials. Hosted on Hostinger.

## Pages

| URL               | What it is                                                                 |
| ----------------- | -------------------------------------------------------------------------- |
| `/`               | Public landing page                                                        |
| `/admin`          | Admin: presentation materials (upload, rename, publish, access passwords) and RSVP responses. `/admin.php` redirects here. |
| `/presentation/`  | Viewers enter an access password and download that presentation's files    |

New uploads are hidden from viewers until the admin publishes them, so they can
be renamed first. Renaming keeps the file type (`.pdf` stays `.pdf`).

Access passwords look like `ZMEL-82B7-CN92`. The admin chooses how long each one
is valid (24 h, 72 h, 7 days, 30 days or a custom number of hours/days, up to a
year) and can revoke one early. Expired or revoked passwords stop working
immediately, including for viewers who are already logged in.

## Development

```
npm install
npm start          # http://localhost:3000
npm test
npm run build      # production build in build/
```

`npm start` doesn't run PHP, so `/admin` and `/presentation` only work locally
through PHP. No installation is needed:

```
npm run get-php       # once: downloads portable PHP into .tools/ (Windows)
npm run setup-admin   # once: creates server/config.php with the admin password
npm run preview       # builds, then serves http://127.0.0.1:8765
```

`npm run serve` serves the existing build without rebuilding. If PHP is already
installed and on your PATH, `get-php` isn't needed.

Local uploads and passwords are stored in `synchro-private/` (git-ignored).

## Event registration

The landing page shows the next announced event with a Register button that
opens a registration dialog (`src/components/form`). Event details are **not
stored in the repository**: they live on the server in
`synchro-private/data/events.json` (git-ignored) and reach the page through
`GET /api/events.php`. If there is no published event, or the API is
unavailable, the page shows the "new session to be announced soon" copy.

To add or change an event, edit `synchro-private/data/events.json` on the
server. `server/events.sample.json` documents the format with a fictional
event. Locally:

```
mkdir -p synchro-private/data
cp server/events.sample.json synchro-private/data/events.json
npm run serve
```

Per event you set `id`, `name`, `dateLabel`, `location`, `venue`, `sessions`
(a `date` and `time` label each, shown in the Upcoming Session section),
`detailsNote`, `startDate`,
`endDate`, the registration window (`opensAt` inclusive, `closesAt`
exclusive), the confirmation messages and `extraFields`. Set `published` to
`true` to show it. Every form always has first name, last name, work email,
organisation, attending (yes/no) and the privacy confirmation; `extraFields`
adds to those (types: text, email, tel, textarea, select, radio, checkbox).
Set `"collectAttendance": false` to leave out the yes/no attendance question;
everyone who registers is then recorded as attending. An extra field with `"placement": "identity"` sits with the name and email
fields; the others appear after the attendance question. A checkbox with
`"impliedBy": "<field name>"` is ticked automatically, and required (in the
form and on the server), whenever that field has a value.

`POST /api/register.php` checks the event, its registration window and its
fields, applies a per-IP rate limit and a honeypot, and saves to
`synchro-private/data/registrations.json`. Registering again with the same
email for the same event updates the earlier entry.

### Confirmation emails

When someone registers as attending, the server emails them the event details,
Google/Outlook calendar links and an `.ics` calendar entry (the same entry, with
the same UID, as the website's download). The confirmation screen mentions the
email only if it was actually sent. No email goes out for a "no" answer, and a
repeat submission from someone already attending doesn't send a second one (a
change from "no" to "yes" does).

It is sent over SMTP from a mailbox on the domain. Create the mailbox in hPanel
(Emails), check that SPF, DKIM and DMARC are in place for the domain, then add
these to `synchro-private/config.php` on the server (see
`server/config.sample.php`): `smtp_host` (`smtp.hostinger.com`), `smtp_port`
(`465`, or `587` for STARTTLS), `smtp_user`, `smtp_password`, `mail_from` and
`mail_from_name`. Without them registration works and no email is sent. If the
mail server is down, the registration is still saved and the error is written to
the PHP error log (no registrant details).

`npm run setup-admin` writes a new `config.php` without the mail settings, so
re-add them whenever you replace the file.

In `events.json`, the optional `emailMessage` adds a paragraph to the email; it
falls back to `successMessage`. The `.ics` is all-day over `startDate`..`endDate`
unless `calendar.start` and `calendar.end` are set (ISO date-times with an offset).
The code is in `public/api/` (`confirmation_lib.php`, `mail_lib.php`,
`calendar_lib.php`). `npm run test:php` checks it, including a delivery against a
fake local SMTP server.

## Deploying to Hostinger

### Automatic upload (GitHub Actions)

After merging to `main`: GitHub → **Actions** → **Deploy** → **Run workflow**
(branch `main`). It runs the tests, builds, and uploads `build/` to
`public_html/`. It never deletes server files and skips `synchro-private/`, so
`config.php`, `events.json`, uploads and registrations are untouched.

One-time setup, in the repository's **Settings → Secrets and variables → Actions**:

- Secrets: `FTP_SERVER` (host name only, no `ftp://` or port), `FTP_USERNAME`,
  `FTP_PASSWORD`. Use a dedicated FTP account limited to `public_html` (hPanel →
  Files → FTP Accounts). Never commit these.
- Optional variables, if the defaults don't fit: `FTP_PROTOCOL` (`ftps`, or `ftp`),
  `FTP_PORT` (`21`) and `FTP_SERVER_DIR` (`/public_html/`).
- On Hostinger, set `FTP_SERVER_DIR` to `./`. The FTP account's "Folder to upload
  files" is `public_html`, so the account already logs in to the web root, and the
  default `/public_html/` creates a second `public_html` inside it. The site then
  keeps serving the old files while the deploy reports success. If that has
  happened, rename or delete the nested `public_html/public_html` folder (a folder
  of that name inside the web root also makes the login land in it) and run the
  deploy again. To check, the web root's `api/` folder should hold the new files.
- Optional approval step: create an Environment called `production` with a
  required reviewer, move the secrets into it, and uncomment `environment:
  production` in `.github/workflows/deploy.yml`.

The uploader keeps a `.ftp-deploy-sync-state.json` file in the upload folder to
remember what it sent. It lists file names and hashes only.

### Manual upload

1. `npm run build`
2. Upload **everything inside `build/`** to `public_html/`, keeping the folder
   structure (including the `synchro-private/` folder and its `.htaccess`). That includes `admin.php`, `admin/`, `static/`, `api/` and `presentation/`.
   `index.html` and `static/` must always be uploaded together, or the site
   shows a blank page.

## One-time server setup for the admin page

The backend keeps its settings and uploaded files in a folder called
`synchro-private`. On Hostinger it lives inside `public_html`, and the
`.htaccess` file that comes with the build blocks all web access to it:

```
public_html/
├── index.html, static/, admin/, api/, presentation/ …   ← contents of build/
└── synchro-private/
    ├── .htaccess     ← included in the build (blocks web access)
    ├── config.php    ← upload this once
    └── data/         ← created automatically (uploads, passwords)
```

1. On your computer run `npm run setup-admin` and choose the admin password
   (at least 12 characters). It writes `server/config.php`, which contains only
   a hash of the password plus a random secret. The file is git-ignored.
2. Deploy as above, which creates `public_html/synchro-private/` with its
   `.htaccess`.
3. In Hostinger's File Manager, upload `server/config.php` into
   `public_html/synchro-private/`.
4. Go to `https://synchroforum.eu/admin` and log in.
5. Check that the folder is locked: opening
   `https://synchroforum.eu/synchro-private/data/files.json` must show
   **403 Forbidden**.

If your hosting lets you create folders next to `public_html`, you can put
`synchro-private` (with `config.php`) there instead; it's used automatically
when it exists.

Until `config.php` is uploaded, the admin page shows "The server is not
configured yet" instead of the login form. Never delete `synchro-private/`
when redeploying: it holds the uploaded materials and passwords.

To change the admin password, repeat steps 1–2. A new config also has a new
secret, which logs everyone out and invalidates all existing access passwords.

### Upload size

The largest upload is limited by PHP. Raise `upload_max_filesize` and
`post_max_size` in hPanel → Advanced → PHP Configuration if needed, and
`max_upload_mb` in `config.php` (default 512 MB).

### Security notes

- The admin password is stored as a salted hash. Access passwords are stored as
  a keyed hash (for logging in) and encrypted with the secret in `config.php`,
  so the admin can show and copy them again from the admin page.
- Logins are throttled to 10 failed attempts per 15 minutes per IP address.
- Login cookies are HttpOnly, Secure and SameSite=Strict.
- Allowed upload types: PDF, Office, Keynote, CSV/TXT, ZIP, images, MP4/MOV,
  MP3/M4A. Files are always sent as downloads, never shown inline.
