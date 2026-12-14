# Matomo Site Kit

Matomo Site Kit connects Drupal to Matomo On-Premise or Matomo Cloud. Enter the
URL of your instance, choose a tracking method, and the site is measured: pages,
searches, forms, accounts, errors and AI chatbots.

![Matomo reports in the Drupal administration](docs/images/reports.webp)

For a full description of the module, visit the
[project page](https://www.drupal.org/project/matomo_site_kit).

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/matomo_site_kit).


## Table of contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [dataLayer](#datalayer)
- [Drupal Commerce](#drupal-commerce)
- [Works with](#works-with)
- [Extending the module](#extending-the-module)
- [Coming from the Matomo Analytics
  module](#coming-from-the-matomo-analytics-module)
- [Content Security Policy](#content-security-policy)
- [Privacy](#privacy)
- [Troubleshooting](#troubleshooting)
- [Maintainers](#maintainers)


## Features

- **Three tracking methods**: a Matomo Tag Manager container, the classic
  tracking code, or PHP, without any script or cookie.
- **A dataLayer filled by Drupal**: type of page, content, taxonomy terms,
  dates, language, login status and environment, ready for your tags.
- **Events without any code**: searches, logins, registrations, webforms,
  contact forms, email and phone links, 403 and 404 pages, Drupal
  messages.
- **Drupal Commerce**: products, carts, checkouts and orders, with the dataLayer
  of Google Analytics 4 or the ecommerce reports of Matomo.
- **AI chatbots**: the pages that ChatGPT, Claude, Perplexity, Gemini or Mistral
  read for their users, which no JavaScript can see.
- **Reports in Drupal**: a dashboard, a Statistics tab on each content, a block
  with the key figures.
- **Annotations** on the Matomo graphs when a content is published.
- **Privacy**: consent modes, cookie banners, Do Not Track, opt-out block,
  hashed User ID, excluded roles and paths.
- **Fast**: one inline script of less than 1 kB before the container, early
  connection to Matomo, and pages that stay in the Drupal caches.
- **12 languages**: Arabic, Chinese (simplified and traditional), Dutch,
  English, French, German, Italian, Japanese, Polish, Portuguese and Spanish.
  Drupal imports them with its other translations.


## Requirements

This module requires no modules outside of Drupal core. You need a Matomo
instance. AI chatbot tracking needs Matomo 5.7 or later.


## Installation

Install as you would normally install a contributed Drupal module. For further
information, see [Installing Drupal
Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

If the [Matomo Analytics](https://www.drupal.org/project/matomo) module is
installed, its URL, site ID, container, excluded roles, User ID and cookie
settings are copied, and tracking stays off. Uninstall it, then choose a
tracking method.


## Configuration

1. Go to Administration > Configuration > Web services > Matomo Site Kit.
2. Enter the URL of your Matomo instance.
3. Choose a tracking method. The options below adapt to it.
4. Use "Test the connection", then save.

![Connection to Matomo](docs/images/connection.webp)

| | Tag Manager | Classic code | Server-side |
|---|---|---|---|
| Asks for | Container ID | Site ID | Site ID and auth token |
| Page views | By your tags | Yes | Yes |
| Downloads and outlinks | By your tags | Yes | No |
| dataLayer | Yes | No | No |
| Custom dimensions | In the container | Yes | Yes |
| Site search, User ID, AI chatbots | Yes | Yes | Yes |
| Logins, logouts, registrations, webforms, contact forms, 403 and 404 pages | dataLayer events | Matomo events | Matomo events |
| Email and phone links, Drupal messages | dataLayer events | Matomo events | No |
| Heartbeat timer, several domains, custom code | In the container | Yes | No |
| Consent options | In the container | Yes | No cookie is set |
| Cookie banner | dataLayer events | Yes | No cookie is set |

Server-side tracking counts the pages served by the Drupal page cache, but not
those served by Varnish, a CDN or the cache of the browser: they never reach
Drupal. If Matomo does not answer, nothing is sent for a minute, so that it does
not slow the site down.

The hit leaves once the page is sent. With PHP-FPM, the visitor never waits for
it. With mod_php or another server API that cannot close the response early, the
request stays open until Matomo answers, up to four seconds: prefer PHP-FPM for
server-side tracking.

Each option shows what it sends:

![Measurement options](docs/images/measurement.webp)

### Reports

Enter an auth token to get a report page in Administration > Reports > Matomo, a
Statistics tab on each content and a "Matomo key figures" block. Users need the
"View Matomo reports" permission.

The token is stored in the Drupal state, so it is never exported with the
configuration. It can also be set in `settings.php`:

```php
$settings['matomo_site_kit.token'] = getenv('MATOMO_TOKEN');
$config['matomo_site_kit.settings']['host'] = 'https://matomo.example.com';
```

Set the URL next to it, as above: the token is sent to the configured instance,
whoever changes it. A token saved with the form is deleted when the URL changes.

### Annotations

Choose content types to add an annotation to the Matomo graphs each time one of
their contents is published.


## dataLayer

With Tag Manager, the module fills `_mtm`, or `dataLayer` if you share it with
Google Tag Manager, before the container starts:

| Key | Example |
|---|---|
| `matomo.host`, `matomo.site_id`, `matomo.container_id` | `https://matomo.example.com` |
| `drupal.environment` | `production` |
| `page_type` | `home`, `article`, `legal`, `taxonomy_tags`, `view_news`, `search`, `webform`, `user_login`, `user_profile`, `error_403`, `error_404` |
| `content_type`, `content_id` | `Article`, `42` |
| `content_title`, `content_path` | `A new tram line`, `/news/new-tram-line` |
| `vocabulary`, `term_parent` | `tags`, `Mobility`, on term pages |
| `content_published`, `content_updated` | `2026-01-01` |
| `locale` | `en` |
| `user_login_status` | `logged_out` |
| `user_id`, `user_role` | When User ID is on |
| `user_data` | When User-provided data is on |
| One key per vocabulary | `tags: "Transport, Housing"` |

`page_type` and `content_type` are the same in every language of the site.
Titles, paths and terms are those of the page.

![dataLayer options](docs/images/datalayer.webp)

These events follow:

- `form_submit`, with `form_id`, `form_name` and `form_submit_text`. It is
  pushed when the browser sends the form, before Drupal validates it. Forms
  submitted in Ajax are not included.
- `login`, `logout` and `sign_up`, on the page that follows.
- `webform_submit` and `contact_form_submit`, with `form_id` and `form_name`,
  once Drupal has accepted the form. Use them for conversions.
- `cmp_consent_granted` and `cmp_consent_denied`, with a cookie banner.
- `click_email` and `click_phone`.
- `error_404` on missing pages, `error_403` when access is denied.
- `view_error_message`, `view_warning_message` and `view_status_message`, with
  `message_text`, for the types of messages you choose. None is by default.
- `search`, with `search_term`, `search_category` and `search_total`, if site
  search is sent to the dataLayer rather than to the tracker. The category is
  `general` for the main search engine, else the name of the search page or
  view.

Drupal does not know its environment. The module reads the one announced by
Acquia, Pantheon, Platform.sh, Lagoon or DDEV, and falls back to `production`.
Elsewhere, name it in the `settings.php` of each environment:

```php
$settings['matomo_site_kit.environment'] = 'staging';
```


## Drupal Commerce

Install the "Matomo Site Kit Commerce" submodule, and turn ecommerce on in the
settings of the Matomo site. It needs Drupal Commerce 3 and follows the tracking
method that you have chosen.

With Tag Manager, the dataLayer gets the [ecommerce events of Google Analytics
4](https://developers.google.com/analytics/devguides/collection/ga4/ecommerce),
which the [Ecommerce
Enhanced](https://openmost.com/matomo/extensions/ecommerce-enhanced) plugin of
Matomo reads too:

| Event | Sent when |
|---|---|
| `view_item_list`, `select_item` | Any view of products is shown, Search API included, then a product is clicked |
| `view_item` | The page of a product is shown, with the variation of its address |
| `view_promotion`, `select_promotion` | A banner is seen, then clicked |
| `add_to_wishlist` | A product is added with the Commerce Wishlist module |
| `add_to_cart`, `remove_from_cart` | The cart has changed, with the quantity added or removed |
| `view_cart` | The cart is shown |
| `begin_checkout`, `add_shipping_info`, `add_payment_info` | The customer reaches or passes these steps, once per order |
| `purchase` | The last page of the checkout is shown, once per order |

```json
{
  "event": "purchase",
  "ecommerce": {
    "transaction_id": "1042",
    "affiliation": "Museum shop",
    "tax": 7.47,
    "shipping": 0,
    "customer_type": "new",
    "payment_type": "Bank transfer",
    "currency": "EUR",
    "value": 37.35,
    "coupon": "OPEN10",
    "items": [
      {
        "item_id": "TRAM-H",
        "item_name": "History of the tram",
        "item_group_id": "1",
        "item_brand": "City press",
        "item_category": "Books",
        "item_category2": "History",
        "item_variant": "Hardcover",
        "affiliation": "Museum shop",
        "coupon": "OPEN10",
        "price": 18.675,
        "discount": 2.075,
        "quantity": 2
      }
    ]
  }
}
```

Prices are those the customer pays, after promotions and without tax: value, tax
and shipping add up to the total of the order. Brand and categories are found
from the name of the fields of the product, such as `field_brand` and
`field_product_category`. If yours are elsewhere, use
`hook_matomo_site_kit_commerce_item_alter()`.

The classic tracking code and the server-side tracking fill the ecommerce
reports of Matomo: product and category views, abandoned carts and orders. They
also send each event above, except the views and the selections, in the
"Ecommerce" category.

A banner needs an attribute in your template, on the link or around it:

```html
<a href="/sale"
   data-matomo-promotion="Summer sale"
   data-matomo-promotion-id="summer"
   data-matomo-creative="Beach"
   data-matomo-slot="home_top">
```

### Carts and orders from the server

With Tag Manager or the classic code, an ad blocker or a closed tab can hide an
order. Turn on "Send carts and orders from the server" in the Measurement tab:
Drupal sends them to Matomo next to the browser, in the same visit when the
browser has the cookie of Matomo. Matomo counts an order number only once, so
the ecommerce tags of your container can stay, unless the anonymization of order
IDs is on in the privacy settings of Matomo. It needs an auth token and the ID
of the Matomo site.

With a cookie banner, or when the tracking code waits for consent, Drupal only
sends the orders of visitors who have the cookie of Matomo. If consent is
managed in your container without one of these banners, Drupal cannot know it:
leave this option off.

Orders that customers never come back to after an external payment page, orders
placed by administrators and refunds are not tracked.


## Works with

- Drupal Commerce: see above.
- Webform and Contact: accepted forms are events, with or without Ajax.
- EU Cookie Compliance, Klaro and COOKiES: the module finds the service or the
  category that applies to Matomo, you can change it in the Privacy tab. The
  choice of visitors is given to the classic tracking code, or to the dataLayer
  for the triggers of your tags.
- Search API and Views: searches are in the Site Search reports.
- Content Security Policy: see below.


## Extending the module

Five hooks, described in `matomo_site_kit.api.php`:

- `hook_matomo_site_kit_page_context_alter()` changes the page data.
- `hook_matomo_site_kit_page_context_keys_alter()` offers more values for custom
  dimensions.
- `hook_matomo_site_kit_events_alter()` declares events that your module notes
  on the server.
- `hook_matomo_site_kit_user_data_alter()` adds the account fields of your site
  to the user-provided data.
- `hook_matomo_site_kit_ecommerce_view_alter()` tells which product a page
  shows, if you do not use Drupal Commerce.


## Coming from the Matomo Analytics module

The settings that both modules have in common are copied when this one is
installed, and tracking stays off. Uninstall the other module, then choose a
tracking method. User IDs do not change.

Custom variables, page titles as a hierarchy, the local copy of `matomo.js` and
Colorbox tracking have no equivalent. Use custom dimensions, the classic custom
code or a Tag Manager container.

If you would rather keep the Matomo Analytics module, [Matomo AI chatbot
tracking](https://www.drupal.org/project/matomo_ai_chatbot_tracking) adds the
pages read by AI chatbots to it. Use one solution or the other, or these pages
are counted twice.


## Content Security Policy

With the Content Security Policy module, the tracking code is allowed by its
hash and your Matomo instance is added to the policy. Add the domains that the
tags of your container need yourself.


## Privacy

- The User ID is a keyed hash of the account ID. Names and form values are never
  added to the dataLayer, with one exception that is off by default: the text of
  Drupal messages, which may repeat what the visitor typed.
- User-provided data is off by default. It adds the SHA-256 hash of the email
  address of logged in users to the dataLayer, for Google Ads enhanced
  conversions. A hashed email is pseudonymous, not anonymous, so under the GDPR
  it is still personal data: use it only with consent.
- Hybrid tracking, with the classic tracking code: every visitor is measured,
  under the consent exemption of your Matomo privacy settings, and Matomo keeps
  the campaign name, the User ID and the other restricted data only once the
  visitor has consented in your cookie banner. It needs Matomo Cloud or Matomo
  6.1, with the CNIL exemption and hybrid tracking turned on for the site in
  Matomo. Older versions track as if consent was not needed.
- Without server-side tracking, logins, logouts, registrations and accepted
  forms are handed over to the next page with the `matomo_site_kit_events`
  cookie. It only holds the name of the event and of the form, and is deleted as
  soon as it is read, after one minute at most.
- Administration pages, content previews, the layout builder, one-time login
  links and password reset pages are never tracked, even when they end with an
  error page.
- The "Matomo opt-out" block lets visitors object to tracking, server-side
  tracking included.


## Troubleshooting

- The status report tells whether tracking is configured.
- Nothing is tracked on administration pages, or for the excluded roles and
  paths.
- If reports are empty, read the recent log messages: they hold the answer of
  Matomo.


## Maintainers

- [Openmost](https://openmost.com)
