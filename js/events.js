/**
 * @file
 * Tracks what the server noted during the previous request.
 */

((Drupal, drupalSettings) => {
  const pattern = /(?:^|; )matomo_site_kit_events=([^;]+)/;

  // Forms submitted in Ajax do not load another page.
  Drupal.behaviors.matomoSiteKitEvents = {
    attach() {
      const { events: settings } = drupalSettings.matomoSiteKit || {};
      const match = document.cookie.match(pattern);
      if (!settings || !match) {
        return;
      }

      // Events are sent once, reloading the page must not repeat them.
      document.cookie = `matomo_site_kit_events=; path=${settings.cookiePath}; max-age=0; samesite=lax`;

      let events;
      try {
        events = JSON.parse(decodeURIComponent(match[1]));
      } catch {
        return;
      }
      const { queue, definitions } = settings;
      window[queue] = window[queue] || [];
      events.forEach((values) => {
        const definition = definitions[values.event];
        if (!definition) {
          return;
        }
        const { category, action } = definition;
        window[queue].push(
          queue === '_paq'
            ? ['trackEvent', category, action, values.event]
            : values,
        );
      });
    },
  };
})(Drupal, drupalSettings);
