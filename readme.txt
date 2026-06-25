=== Djebel UTM ===

Automatically appends utm_source (and optional utm_medium / utm_campaign) to outgoing
external links so you can attribute the traffic you send to your other properties.

== How it works ==

Hooks the `app.page.full_content` filter (priority 90) and tags every
`<a href="http(s)://...">` that points to a different host than the current site.

- External links only by default (internal links are skipped).
- Efficient: a cheap `http` presence check runs first, and the regex only matches
  absolute http(s) hrefs, so relative / internal links never enter the callback.
- A link that already has a `utm_source` is left untouched, unless `overwrite_existing`
  is turned on.

== Configuration (app.ini) ==

  [plugins]
  ; turn the whole plugin off
  djebel-utm.enabled = 0

  ; utm_source value to append (default: the current site host)
  djebel-utm.source = svetlio.com

  ; optional extra params (omitted when empty)
  djebel-utm.medium = referral
  djebel-utm.campaign = site-links

  ; also tag internal links (default: 0 = external only)
  djebel-utm.process_internal = 1

  ; overwrite a utm_source that's already on the link (default: 0 = leave it)
  djebel-utm.overwrite_existing = 1

== Filters ==

  app.plugin.utm.process_url  ($process_bool, $ctx['href'], $ctx['host'])
    Return false to skip tagging a specific link.

== Author ==

Svetoslav Marinov (Slavi) — https://orbisius.com
