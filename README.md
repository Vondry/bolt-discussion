# Bolt Discussion

A pluggable, themeable discussion / comments module for **Bolt CMS 6**.

- Anyone (logged-in or anonymous) can post comments
- One-level threaded replies (no deep nesting)
- Emoji reactions (configurable set, deduped per visitor)
- PHP-rendered initial page to avoid layout shift, then async submit and REST polling for live updates
- Editor-level Bolt users (`ROLE_EDITOR`) can delete from the frontend and moderate in the Bolt admin
- Decoupled from contenttypes: a discussion is identified by an arbitrary string
  `reference`, so you can place many independent discussions anywhere
- Fully themeable per project via `--bd-*` CSS custom properties
- Honeypot + optional spam regex + IP rate-limiting; `auto` or `queue` moderation
- Reading a page sets no cookie and starts no session, so [pages can be cached](#caching-pages)

## Requirements

- Bolt CMS `^6.0`, PHP `>=8.2`

## Installation

1. **Require the package** (published, or as a local Composer `path` repository):

   ```bash
   composer require tomvondracek/bolt-discussion
   ```

   The built CSS and JavaScript are part of the package.

2. **Copy routes/services and create the tables:**

   ```bash
   bin/console extensions:configure
   bin/console doctrine:migrations:diff        # generates the create-tables migration
   bin/console doctrine:migrations:migrate
   bin/console cache:clear
   ```

   `extensions:configure` copies the extension's `config/services.yaml` to
   `config/packages/extension_bolt-discussion.yaml`, which registers the entity
   mapping, the `@bolt-discussion` Twig namespace and the translation catalogs.
   No manual edit of `config/packages/doctrine.yaml` is needed.

## Upgrading

When updating to a new version, re-run `doctrine:migrations:diff` / `migrate`
in your project so any entity changes are migrated into your database. See
[`CHANGELOG.md`](CHANGELOG.md) for per-version upgrade notes.

## Usage

Place a discussion anywhere in a frontend template. The `reference` identifies an
independent thread. It has 1 to 191 characters: letters without accents, digits, and
`_ . : -`. Use a record's id or slug, not its title. References should differ in more than
upper and lower case, because some databases treat `Demo` and `demo` as the same.

```twig
{{ discussion('record-' ~ record.id, { title: 'Comments' }) }}

{# show a count somewhere else #}
{{ discussion_count('record-' ~ record.id) }} comments

{# readable, but closed for new comments #}
{{ discussion('record-' ~ record.id, { closed: true }) }}
```

With an invalid reference, both functions throw an exception while `kernel.debug` is on; in
production they log an error and print nothing (or `0`).

The public API answers only for discussions that a template prints: the page holds a signed URL.
A signature does not expire, so somebody who has opened a discussion can still write to it with
their own requests after it was closed or taken off the page. To stop that, change the reference.
With `require_signed_reference: false`, `closed` only removes the forms: a request without a
signature does not say that the discussion is closed, so the API accepts its comment.

### Caching pages

What an anonymous visitor gets can be kept by a shared cache (reverse proxy, CDN). When a page shows
something personal, the extension sets it to `Cache-Control: private`: for people who are logged in,
and for visitors who see their own reactions. Use a cache that respects that header, and don't put
`discussion()` in a Twig `{% cache %}` block, which would show the page of one visitor to all.

### Per-instance copy

The second argument is an options map, so each discussion can carry its own
composer text (handy when one page hosts several). Each option falls back to the
translated default, and you translate it yourself — pass a literal, or your own
`|trans` call:

```twig
{{ discussion('event-2027', {
    title: 'Lineup ideas',
    namePlaceholder: 'name.placeholder'|trans,
    commentPlaceholder: 'What should we book?',
    replyPlaceholder: 'Write a reply…',
    submitLabel: 'Send it'
}) }}
```

| Option               | Overrides                         |
|----------------------|-----------------------------------|
| `title`              | Heading above the thread          |
| `namePlaceholder`    | The name field placeholder        |
| `commentPlaceholder` | The comment box placeholder       |
| `replyPlaceholder`   | The reply box placeholder         |
| `submitLabel`        | The post-comment button label     |
| `closed`             | `true` hides the forms and refuses new comments |

The extension injects its CSS/JS only on pages that actually contain a mount.
The initial comment page and composer are rendered during the PHP request, so
the widget has its final layout before JavaScript runs. JavaScript hydrates that
markup and is then used only for interactions, older pages, and live polling.

## Configuration

Edit `config/extensions/bolt-discussion.yaml` (created on first run):

| Key                  | Default                       | Description                                            |
|----------------------|-------------------------------|--------------------------------------------------------|
| `moderation`         | `auto`                        | `auto` publishes immediately; `queue` holds anonymous comments as *pending* (logged-in users always auto-publish). Any other value counts as `queue` and is logged |
| `poll_interval`      | `10000`                       | Polling interval in ms, at least `2000`; `0` disables polling. Polls pause in hidden tabs and get rarer while the server fails |
| `page_size`          | `10`                          | Root comments per page (newest first); "Load more" reveals older ones. Clamped to 1..100. Clients of the API can ask for less with `per_page`, not for more. Of the replies, up to 20 per comment are loaded, and fewer (at least 3) when many comments of the page have replies; "Show more replies" reveals the rest |
| `reactions_enabled`  | `true`                        | Toggle reactions                                       |
| `reactions`          | `['👍','❤️','😂','🎉','😮']`  | Allowed reaction emoji                                 |
| `replies_enabled`    | `true`                        | Toggle one-level replies                               |
| `max_length`         | `2000`                        | Max comment length                                     |
| `require_name`       | `true`                        | Require a name from anonymous posters                  |
| `spam_regex`         | `''`                          | If set, comments whose name or text matches are stored as spam. While it is broken, comments wait for approval and a warning is logged |
| `rate_limit_seconds` | `10`                          | Min seconds between anonymous posts from one IPv4 address or IPv6 /64 network; `0` disables (logged-in users are never throttled) |
| `reaction_rate_limit` | `20`                         | Max reaction clicks (adding or removing) per address and window; `0` disables (logged-in users are never throttled) |
| `reaction_rate_limit_seconds` | `60`                 | Length of the reaction rate-limit window, in seconds   |
| `require_signed_reference` | `true`                  | The API answers only for discussions that a template prints. `false` accepts any valid reference, for your own clients of the API |

A request above a limit gets status 429 with `Retry-After`. The limits are counted in Symfony's
`cache.app` pool; with several servers, use a pool that they share. A pool that stores files keeps
expired entries until `bin/console cache:pool:prune` runs, so run it regularly.

> **Behind a proxy or CDN?** The per-IP limits (`rate_limit_seconds`,
> `reaction_rate_limit`) and reaction de-duplication only work if Symfony sees
> the real client IP. Configure
> [`framework.trusted_proxies`](https://symfony.com/doc/current/deployment/proxies.html)
> for your environment — otherwise every visitor appears to share the proxy's IP
> (over-throttling) or a spoofed `X-Forwarded-For` could bypass the limits. If the
> server knows no address at all (nginx on a unix socket), all visitors share one
> limit too, and a warning is logged.

## Theming

The widget is designed to be re-skinned without touching the extension. **Every**
visual value resolves to a `--bd-*` custom property declared on `.bolt-discussion`,
covering colour, type, radii, spacing, shadow, the per-author avatars, and the
reply-thread connector. There are two ways to customize:

**1. Re-declare variables** (the usual path) — map them onto your design tokens:

```css
.bolt-discussion.bolt-discussion {
    /* colour */
    --bd-color-accent: var(--color-brand);
    --bd-color-surface: var(--color-white);
    --bd-color-border: var(--color-gray-200);
    /* type & shape */
    --bd-font: var(--font-body);
    --bd-radius: 12px;
    --bd-radius-pill: 999px;
    /* avatars (hue is set per-author; tune saturation/lightness/shape) */
    --bd-avatar-radius: 50%;
    --bd-avatar-sat: 58%;
    --bd-avatar-light: 48%;
    /* reply connector */
    --bd-thread-line: var(--color-gray-200);
}
```

(The doubled `.bolt-discussion` selector raises specificity so your overrides win
regardless of stylesheet load order.)

**2. Override BEM classes** for structural or typographic flourishes, e.g.:

```css
.bolt-discussion .bolt-discussion__author { text-transform: uppercase; }
.bolt-discussion .bolt-discussion__avatar { box-shadow: 0 0 0 2px var(--color-brand); }
```

See the rockfest theme (`public/theme/rockfest/css/discussion-theme.css`) for a
complete "gig-poster" example combining both.

**3. Replace the markup** — copy the extension's `templates/mount.html.twig` to
`bolt-discussion/mount.html.twig` in your active theme. When that file exists it
is rendered instead of the shipped one, with the same variables. (A theme cannot
shadow `@bolt-discussion/mount.html.twig` directly: Bolt prepends the theme
directory to Twig's main namespace only, so the override needs its own path.)

### Built-in UX

Modern thread UI out of the box: top composer with an auto-growing field,
colour-coded initial avatars, locale-aware relative timestamps
(`Intl.RelativeTimeFormat`), reaction chips with a `＋` emoji picker, and
collapsible reply threads with a connector line. Respects
`prefers-reduced-motion` and ships visible keyboard focus.

### Returning visitors and stored data

Reading a discussion stores nothing in the browser. What visitors do is remembered without any
login:

- **Name** — the last name posted is stored in `localStorage` (`bolt-discussion:name`)
  and prefilled into the composer and reply forms, so people don't retype it.
- **Reaction state** — whether you already reacted to a comment ("mine") is tracked
  per visitor. The first reaction sets a year-long `bd_visitor` cookie with a random id.
  Anonymous ids are validated and namespaced, so they can never impersonate a logged-in
  user's reactions.
- **Session** — the first comment or reaction starts a PHP session for the CSRF token.

The database holds the name and the text of a comment, and the random id of a reaction. IP
addresses are not stored: the limits keep a hash in the cache for the length of their window (with a
cache of files, until `cache:pool:prune`).
Deleting a comment removes it, its replies and its reactions from the database.

### Logged-in users

Comments of logged-in users have the display name of their account, whatever name the request sends,
and are published at once. The "staff" badge is for those who may moderate (`ROLE_EDITOR`).

## Admin

A **Discussion** entry appears in the Bolt admin sidebar (`/bolt/extension/discussion`),
listing discussions grouped by reference with per-thread approve / delete / mark-spam.
A thread shows the latest 20 replies of each comment, with a link to all of them. Comments that wait
for approval are also listed together, the oldest first. Comments of logged-in users show the user
name of the account.

Versions before 2.2 kept deleted comments and hashed IP addresses in the database. Remove them
once with:

```bash
bin/console bolt-discussion:purge
```

## Translations

All user-facing text (frontend widget, validation/API errors, and the admin
screens) is translated via the `bolt_discussion` translation domain. Catalogs
ship for **English, Czech, German, Polish and Dutch** in `translations/`
(`bolt_discussion.<locale>.yaml`), using the English source string as the key.

`extensions:configure` registers the path automatically (it copies
`framework.translator.paths` into `config/packages/extension_bolt-discussion.yaml`).
Frontend JS strings are translated server-side and passed to the widget via a
`data-i18n` attribute. To add a locale, drop a `bolt_discussion.<locale>.yaml`
file in `translations/` and clear the cache.

## Development

```bash
composer install
npm ci

vendor/bin/phpunit
vendor/bin/ecs check
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/rector process --dry-run

npm run test:js        # node --test with jsdom, tests/js/
npm run build          # assets/ → public/build/ (commit the result)
```

The widget tests take over real markup from `tests/js/fixtures/`. After a change of
`mount.html.twig`, write it again with
`UPDATE_FIXTURES=1 vendor/bin/phpunit tests/Integration/ServerMarkupTest.php`.

The tests use SQLite. CI runs those in `tests/Integration/` that depend on the database on MariaDB,
where the default collation treats all emoji as equal, and on MySQL as well. To do that locally, set
`TEST_DATABASE_URL`, e.g. `pdo-mysql://root:root@127.0.0.1/test?serverVersion=10.11.0-MariaDB`. The
tests create the extension's tables anew there, so use an empty database.

To try it in a Bolt project from a local checkout:

```bash
composer config repositories.bolt-discussion '{"type":"path","url":"../bolt-discussion"}'
composer require tomvondracek/bolt-discussion:@dev
bin/console extensions:configure --with-config
```

## License

MIT, see [LICENSE](LICENSE).
