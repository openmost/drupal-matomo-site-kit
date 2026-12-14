# Changelog

All notable changes to this module are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/).


## Unreleased

### Added

- Hybrid tracking, a consent option of the classic tracking code: every visitor
  is measured, and Matomo keeps all the data once the visitor consents. It
  needs Matomo Cloud or Matomo 6.1. Orders sent from the server carry the
  consent of the visitor.


## 1.0.0-beta5 - 2026-12-09

### Changed

- The libraries carry the version of the module instead of the version of
  Drupal core.


## 1.0.0-beta4 - 2026-12-09

### Changed

- The bundled translations are a first seed: they are imported when the module
  or a language is installed, without replacing existing strings, and Drupal
  fetches the community translations from localize.drupal.org.
- The Matomo script check follows no redirect, like every other call to Matomo.
- The report header no longer turns off the render cache.
- README: server-side tracking works best with PHP-FPM, and a hashed email is
  pseudonymous, not anonymous, under the GDPR.

### Fixed

- Matomo Cloud: the CDN address of an account with a custom domain, and an
  address typed with `http://`, are accepted as the Matomo URL.
- Matomo Cloud accounts on `innocraft.cloud` load their files from the CDN.


## 1.0.0-beta3 - 2026-12-03

### Fixed

- The AI chatbots are the same as in Matomo: Google-GeminiNotebook, the new name
  of NotebookLM, is recorded, and agents that Matomo ignores are not sent.


## 1.0.0-beta2 - 2026-12-03

### Changed

- `content_type` is the same in every language of the site.


## 1.0.0-beta1 - 2026-12-03

### Added

- Three tracking methods: a Matomo Tag Manager container, the classic tracking
  code, or requests sent by Drupal without any script or cookie.
- A dataLayer filled by Drupal: type of page, content, taxonomy terms, dates,
  language, login status and environment, in `_mtm` or `dataLayer`.
- Events for searches, logins, logouts, registrations, webforms, contact forms,
  email and phone links, 403 and 404 pages and Drupal messages.
- Custom dimensions filled from the page, the content and the user.
- Matomo Site Kit Commerce, a submodule for Drupal Commerce: ecommerce events of
  Google Analytics 4 in the dataLayer, ecommerce reports of Matomo, and carts
  and orders sent from the server next to the browser.
- Pages read by AI chatbots, for the reports of Matomo 5.7 and later.
- Reports in the administration, a Statistics tab on each content and a block
  with the key figures.
- Annotations on the Matomo graphs when a content is published.
- Consent modes, support for EU Cookie Compliance, Klaro and COOKiES, Do Not
  Track, an opt-out block, a hashed User ID, excluded roles and paths.
- The settings shared with the Matomo Analytics module are copied on
  installation.
- Translations in Arabic, Chinese (simplified and traditional), Dutch, French,
  German, Italian, Japanese, Polish, Portuguese and Spanish.
- Support for Drupal 10.3, 11 and 12.
