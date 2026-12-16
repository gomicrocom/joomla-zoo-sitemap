# Joomla / ZOO Sitemap Generator

A standalone, configuration-driven PHP CLI tool that generates an XML sitemap from Joomla and optional YOOtheme ZOO content, using the installed Joomla and ZOO routers instead of crawling the website to discover URLs.

The project originated from a working sitemap workflow on a Joomla 6.2 / ZOO 4.1.68 installation. The generalized version is an initial **0.1.0 development release**; test it in dry-run mode before deploying it on another website.

## Features

- Published Joomla articles, ZOO categories and selected ZOO item types
- Publication windows and guest access levels
- Existing Joomla menu context and native component routing
- Duplicate URL removal and exclusion of non-SEF routes
- Optional sequential HTTP checks (status, redirect, robots meta/header and declared canonical)
- Official Sitemap XSD validation
- Atomic replacement of the live XML sitemap only after all mandatory checks pass
- No third-party sitemap extension or database credentials in this repository
- No changes to Joomla or ZOO source code

## Requirements

- Joomla 6.2 with PHP 8.3 or compatible installed runtime; earlier versions are not yet verified
- Optional YOOtheme ZOO 4.1.68; other versions need testing
- PHP CLI with DOM/libxml and cURL, and the extensions normally required by Joomla
- HTTPS site installed at the domain root (subdirectory installs and explicit ports are not currently supported)
- A user account able to read the Joomla configuration and write the site root; do not run as root
- The official sitemap schema from https://www.sitemaps.org/schemas/sitemap/0.9/sitemap.xsd

## Installation

Example layout (adapt these paths to your host):

```text
/home/siteuser/
    sitemap-config.php
    sitemap.xsd
    public_html/
        cli/
            joomla-sitemap.php
        sitemap.xml
        robots.txt
```

1. Copy `joomla-sitemap.php` into the Joomla `cli/` directory.
2. Copy `sitemap-config.example.php` as `sitemap-config.php` **one directory above** the Joomla web root. Set the actual HTTPS origin, preferred menu type and ZOO options.
3. Download the official XSD to the configured location, outside the public web root.

```sh
curl -fsS https://www.sitemaps.org/schemas/sitemap/0.9/sitemap.xsd \
  -o /home/siteuser/sitemap.xsd
```

4. Run the syntax check and dry run as the site user:

```sh
cd /home/siteuser/public_html
php -l cli/joomla-sitemap.php
php cli/joomla-sitemap.php --dry-run
php cli/joomla-sitemap.php --dry-run --verbose
```

5. Review the generated routes and exclusions, then check actual HTTP responses:

```sh
php cli/joomla-sitemap.php --dry-run --check-http
```

6. Back up any existing sitemap. Publish only after the checks pass:

```sh
php cli/joomla-sitemap.php --publish --check-http
```

The tool refuses to publish without HTTP checking. HTTP errors, redirects, conflicting canonicals or XSD errors prevent replacement of the previous sitemap. Explicit noindex responses are excluded. Lack of a canonical declaration is reported, not treated as an error. The tool generates `<loc>` entries only; it does not invent modification dates.

Add a line to your existing `robots.txt` using **your** URL:

```text
Sitemap: https://example.org/sitemap.xml
```

Submit the sitemap to relevant search engines if desired.

## Configuration

| Option | Purpose |
| --- | --- |
| `base_url` | Site HTTPS origin without a path, port or credentials. |
| `zoo_enabled` | Enable ZOO data and routing. For Joomla-only sites set to false. |
| `zoo_types` | Array of included ZOO item types; empty array for direct menu-linked items only, null for all published types. Direct menu-linked public items are considered regardless of type. |
| `preferred_menu` | Menu type to prefer when selecting one of several direct menu routes. |
| `schema_path` | Local path of the official sitemap XSD. |
| `http_delay_ms` | Delay between page checks, clamped to 100–5000 ms. |

The script intentionally excludes non-SEF routes containing query parameters or `/component/` rather than guessing SEO-friendly URLs. Give content suitable published Joomla menu contexts where required. For ZOO, a published menu entry pointing to the application's front page can provide a route context; it need not appear in the visible navigation. Review any changed existing URLs and redirects before making menu changes.

## Automation

Example user crontab, once the initial publication succeeds:

```cron
20 0 * * * /usr/local/bin/php /home/siteuser/public_html/cli/joomla-sitemap.php --publish --check-http >> /home/siteuser/sitemap-cron.log 2>&1
```

Adjust PHP path and time to your host. A full HTTP check makes one sequential GET per candidate URL; the configurable pause and timeouts limit load, but execution can take minutes. Choose frequency appropriate to your site, monitor the log and rotate it as needed. The lock prevents overlapping publish runs.

## Scope and limitations

- This is a CLI tool, not a Joomla extension. It does not supply an administrator UI.
- The initial scope is Joomla articles and ZOO items/categories; other components, custom multilingual routing and subfolder installs are not implemented.
- Guest access, category ancestry, menu settings and publication dates are evaluated from the installed data. The HTTP check detects explicit noindex and differing canonicals, but does not guarantee search-engine indexing, canonical uniqueness, correct content identity or absence of soft-404 pages. It does not emulate a search engine or parse robots.txt.
- Route selection depends on your installed Joomla and ZOO routers. Review dry-run samples and the findings before publishing; HTTPS certificate validation remains enabled.
- On the tested original site, omitting individual comic and quotation entries was an editorial decision, not a universal rule. Choose the item types for your own site.
- The generic adaptation has not yet been integration-tested outside the original installation. Contributions and compatibility reports are welcome.

## License

The original code in this repository is available under the **GNU General Public License, version 3 or (at your option) any later version** (SPDX: GPL-3.0-or-later). See [LICENSE](LICENSE). Joomla and ZOO are separate projects; their source code is not included here.

