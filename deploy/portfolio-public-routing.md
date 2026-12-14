# Public portfolio routing

The production vhosts for `sobirjonswe.com`, `client.sobirjonswe.com` and
`recruiter.sobirjonswe.com` live on the host. Use
`nginx-portfolio-public.conf` as a server-level include in the existing
HTTPS vhost or vhosts. Keep their frontend document root, certificate, API,
asset and other site-specific locations. Replace the existing catch-all
SPA fallback and the existing 404 location and directive with the equivalents
in the include. Merge any existing sitemap and project locations into the
include so they cannot bypass publication checks.

The FastCGI locations expect the installed Laravel release at
`/var/www/sobirjon-portfolio/api`, PHP-FPM on
`/run/php/php8.4-fpm.sock`, and the release root inherited from the vhost.
Check the active paths and ensure no enclosing `^~` location or preceding
regular expression catches a managed route before this include does.

Deploy the compatible backend before enabling the include, then deploy the
matching frontend. The contact changes in this release require a
[reviewed schema rollout](../docs/contact-delivery.md). Use `nginx -t` before
reloading. Stage changes to all
three hosts together. Unpublished project access through aliases, the public
sitemap, and files under the reserved template directory must be checked on
each applicable host.

- A known published project and its supported language paths return 200.
- After an isolated staging hide, the project and its trailing-slash and
  `index.html` aliases return 404 without project content, and its links
  disappear from the page HTML and sitemap. Republishing reverses the change.
- Unknown paths, project IDs, missing assets and direct template requests
  return 404. Check an unknown route in each locale.
- Imported Blog and News entries keep their published deep URLs. An
  `index.html` or trailing-slash alias redirects to the canonical URL. A
  newly published V9 entry appears without rebuilding and returns 404 after
  unpublishing. Check the localized listing, detail and sitemap.
- Built-in project share cards return WebP while their cases are public.
  Check that their public image URLs return 404 after hiding the cases.
- Existing CV downloads, assets, Laravel API and admin pages still work.

Keep a copy of the previous Nginx configuration and frontend/backend release
IDs. In a rollback, restore the matching routing and artifact versions
together. Confirm Nginx syntax, HTTP status, and the publication behavior
after any rollback. Keep a publication-aware version if unpublished content
must remain excluded from public responses.

[Nginx routing reference](https://nginx.org/en/docs/http/ngx_http_core_module.html#try_files)

## Editorial cutover

Blog and News use the V9 editorial collection. Before switching the frontend,
pause updates in the old Laravel editor and run the import from the active
backend directory as the PHP-FPM user. The first command validates and lists
pending public URLs. Review the paths and resolve any reported conflict before
applying.

```bash
sudo -u www-data php portfolio/import-editorial.php
sudo -u www-data php portfolio/import-editorial.php --apply
sudo -u www-data php portfolio/import-editorial.php
```

The final check should report zero pending imports. The importer writes a private
backup when an existing CMS file changes. It preserves the known public deep
paths, translated plain text and publication dates. It leaves drafts, scheduled
entries, galleries, comments and likes in Laravel for review. Review any
galleries on published legacy posts before cutover so the editorial owner can
carry forward supporting media as needed. Use the V9 editor for subsequent
publishing and translate any titles or body text that fall back to an existing
language.
