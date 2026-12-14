/**
 * @file
 * Hands the choice made in the cookie banner over to Matomo.
 */

((window, document, Drupal, drupalSettings) => {
  const settings = (drupalSettings.matomoSiteKit || {}).consent;
  if (!settings) {
    return;
  }

  const { queue, service, granted, denied, hybrid } = settings;
  let previous;
  const update = (consent) => {
    // No choice has been made yet, or it is the same as before.
    if (typeof consent !== 'boolean' || consent === previous) {
      return;
    }
    previous = consent;
    window[queue] = window[queue] || [];
    const command = consent ? granted : denied;
    if (!hybrid) {
      window[queue].push(command);
      return;
    }
    // Before Matomo 6.1, forgetConsentGiven() opts the visitor out.
    window[queue].push([
      function call() {
        if (this.requireConsentForRestrictedData) {
          this[command[0]](...command.slice(1));
        }
      },
    ]);
  };

  const providers = {
    eu_cookie_compliance() {
      const banner = Drupal.eu_cookie_compliance;
      if (!banner || !banner.hasAgreed) {
        return;
      }
      const read = () =>
        update(
          banner.getCookieStatus() === null
            ? undefined
            : banner.hasAgreed(service || undefined),
        );
      read();
      // The status and the categories are saved one after the other.
      window
        .jQuery(document)
        .on(
          'eu_cookie_compliance.changeStatus eu_cookie_compliance.changePreferences',
          () => setTimeout(read),
        );
    },

    klaro() {
      const { manager } = Drupal.behaviors.klaro || {};
      if (!manager) {
        return;
      }
      const read = () =>
        update(manager.confirmed ? Boolean(manager.consents[service]) : null);
      read();
      manager.watch({
        update(source, name) {
          if (name === 'saveConsents') {
            setTimeout(read);
          }
        },
      });
    },
  };

  if (settings.provider === 'cookies') {
    // Sent when the page is ready, then each time the choice changes.
    document.addEventListener('cookiesjsrUserConsent', ({ detail }) => {
      const { name = 'cookiesjsr' } =
        ((drupalSettings.cookiesjsr || {}).config || {}).cookie || {};
      if (document.cookie.includes(`${name}=`)) {
        update(Boolean(detail.services && detail.services[service]));
      }
    });
    return;
  }

  // The banners have started once the page is loaded.
  const start = providers[settings.provider];
  if (document.readyState === 'complete') {
    start();
  } else {
    window.addEventListener('load', start);
  }
})(window, document, Drupal, drupalSettings);
