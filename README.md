# nerditbetter® for Craft CMS
The official nerditbetter integration for Craft CMS.

[nerditbetter®](https://nerditbetter.com/) is a marketing intelligence platform that combines website analytics, SEO, GEO and marketing data to help businesses better understand their digital performance and make data-driven marketing decisions.

This plugin connects Craft CMS websites with nerditbetter.

## Features
- Website analytics
- Page view and event tracking
- Session recording
- Server-side data transmission to nerditbetter
- Craft CMS multi-site support

## Requirements
- PHP 8.2 or newer
- Craft CMS 5.6 or newer (within Craft 5)
- An active nerditbetter® subscription

More information about nerditbetter and available plans can be found at [nerditbetter.com](https://nerditbetter.com/).

## Installation
Install the plugin using Composer:

```bash
composer require nerditbetter/craft-nerditbetter
```

Then install the plugin in the Craft CMS control panel or via the command line:

```bash
php craft plugin/install nerditbetter
```

## Configuration
The plugin can be configured individually for each Craft CMS site.
This allows multiple websites within the same Craft CMS installation
to be connected to separate nerditbetter projects.

### Site-specific settings
Each site has its own tracking configuration, including:

- Ingest key
- Ingest URL
- Tracking settings
- Session recording settings
- Cookie settings

Use the site selector in the Craft CMS control panel to switch
between sites. Changes to one site do not affect other sites.

### Ingest key
The ingest key can be configured in the plugin settings or through
an environment variable.

For installations with a single Craft CMS site:

```dotenv
TRACKING_INGEST_KEY=your-ingest-key
```

For multi-site installations, use site-specific environment variables
based on the uppercase Craft CMS site handle.

Example for sites with the handles `main` and `shop`:

```dotenv
TRACKING_INGEST_KEY_MAIN=your-ingest-key
TRACKING_INGEST_KEY_SHOP=your-ingest-key
```

Environment variables take precedence over keys saved in the plugin
settings. Site-specific environment variables can also be used in
single-site installations.

Tracking data is not collected for sites without a configured
ingest key.

### Ingest URL
By default, tracking data is sent to:

`https://tm.nerditbetter.com`

The default ingest URL for the entire Craft CMS installation can
be overridden in `config/nerditbetter.php`:

```php
use craft\helpers\App;

return [
    'ingestUrl' => App::env('TRACKING_INGEST_URL') ?: 'https://tm.nerditbetter.com',
];
```

An individual ingest URL can also be configured for each site,
either in the plugin settings or through site-specific environment
variables:

```dotenv
TRACKING_INGEST_URL_MAIN=https://tm.nerditbetter.com
TRACKING_INGEST_URL_SHOP=https://tm.nerditbetter.com
```

Site-specific environment variables take precedence over URLs saved
in the plugin settings, even if they contain an invalid URL.

If no site-specific URL is configured, the installation default
is used.

### Cookie isolation
When multiple sites share the same hostname and have overlapping
URL paths, the plugin automatically separates visitor cookies by
appending the site handle to the default cookie name.

Consent cookies are also scoped to the respective site.

Custom visitor cookie names configured in the plugin settings
remain unchanged.

### Tracking behaviour
Disabling website tracking for a site disables:

- Tracking script injection
- Browser event collection
- Visitor cookie handling

Formie submission tracking and events explicitly triggered from
Twig are handled independently.

Disabling page view tracking does not disable browser interaction
events. However, the following features are disabled on newly
rendered pages:

- Engagement measurements
- Core Web Vitals
- Session recording

After changing tracking settings, clear any full-page or CDN HTML
caches to ensure the changes take effect.

## Data delivery
Tracking events are stored in an internal queue and transmitted
to nerditbetter by a background process:

```bash
php craft nerditbetter/outbox/flush
```

The process is triggered automatically after requests that store
tracking events or require a refresh of the session recording
settings. Data transmission takes place separately from the
website response.

The process continues until the queue is quiet. Subsequent
requests restart it when deferred events become ready for delivery.

### Multi-site delivery
Each site's tracking events are processed independently.

- Events are delivered in the order they were stored for each site.
- Temporary delivery errors are retried automatically.
- Invalid events do not block subsequent events.
- Delivery issues affecting one site do not block other sites.
- Queued events remain pending if a site's ingest key is missing.
- Events associated with deleted sites are rejected.

Delivery retries and configuration errors are logged in
`storage/logs`.

### Multi-server environments
When multiple web servers share the same Craft CMS database,
Craft's storage directory must also be shared to coordinate
background delivery processes.

### Session recording configuration
Session recording settings are retrieved from nerditbetter
and cached within Craft CMS on a per-site basis.

If the cache is empty, session recording becomes available
on a subsequent page view after the settings have been retrieved.

## License
Proprietary. All rights reserved.

Copyright © 2026 Markus Antoni.