# eb_app

A small phone app served by the site itself at **/app**. You add it to the
iPhone Home Screen, and it opens full screen like a normal app. It has four tabs:

- **New blog**: title, date, optional hero picture, and text with headings.
  It creates an `eb_blog` post with its Canvas page, either as a draft or
  published.
- **Media**: choose pictures from the phone (or take one with the camera),
  add alt text, and save each one as an **Image** media item.
- **Schedule**: the parenting schedule, read from `/api/parenting-schedule`.
- **School**: the school schedule (AM/PM transport, responsible parent,
  notes and no-school days) for Finnley or Amelia, read from
  `/api/school-schedule`. Shown only when the `school_schedule` module is
  enabled.

It signs in with the normal Drupal login, so it needs no Claude, connector,
OAuth or API keys. Every change it makes sends Drupal's CSRF token.

## Permissions

- `use eb app`: open the app and create posts and pictures. Admins already
  have it. Give it to another role only if that role should post.
- The Schedule tab also needs `access parenting schedule`.
- The School tab also needs `access school schedule`.

### App User role

The module ships an **App User** role (`app_user`) for people who should only
see the schedules, e.g. Sarah or Joni: `use eb app`, `access parenting schedule`
and `access school schedule`. They get the Schedule and School tabs; New blog
and Media are hidden, and the site refuses blog posts and pictures from them.

- New sites: created from `config/optional/user.role.app_user.yml` when the
  module is installed.
- Existing sites: created by `eb_app_post_update_add_app_user_role()` when
  you run `drush updb`. Export it with `drush cex` so `drush cim` keeps it.

Give someone access:

```bash
drush user:create sarah --mail=sarah@example.com
drush user:role:add app_user sarah
drush uli --name=sarah   # one-time link to set a password
```

## Deploy to ericbremner.ca

1. Push this folder to its own repository, `ebremner17/eb_app`, like the
   other custom modules.
2. In the site's `composer.json`, add the repository and require the module:

   ```json
   { "type": "vcs", "url": "https://github.com/ebremner17/eb_app" }
   ```

   ```bash
   composer require ebremner17/eb_app:1.0.x-dev
   ```

3. Remove the abandoned connector packages, which need `ext-sodium`:

   ```bash
   composer remove ebremner17/eb_mcp drupal/simple_oauth
   ```

   Also remove the `ebremner17/eb_mcp` repository entry. Do not deploy the
   `keys/` folder.
4. On the server:

   ```bash
   drush en eb_app -y && drush cr
   ```

5. Pictures are shrunk on the phone to at most 2400px (about 1–3 MB). Make
   sure PHP's `upload_max_filesize` and `post_max_size` are at least 10M
   (cPanel → Select PHP Version → Options).

## Put it on the iPhone

1. Open **Safari** and go to `https://ericbremner.ca/app`.
2. Sign in when asked. The site sends you back to the app.
3. Tap **Share** → **Add to Home Screen** → **Add**.
4. Open it from the "Eric" icon. It stays signed in for as long as the
   Drupal session lasts. If it ever asks again, sign in once more.

## Files

- `assets/app.html`: the whole app page (HTML, CSS and JS in one file).
- `assets/*.png`: Home Screen icons.
- `src/AppContent.php`: creates posts and media. The same rules apply as on
  the site: only `<h2>`, `<h3>` and `<p>` are kept, and alt text is required.
- `src/Controller/AppController.php`: the page, manifest and JSON endpoints.
