/**
 * @file
 * Tracks clicks on email and phone links.
 */

((document, drupalSettings) => {
  const { contact: queue } = drupalSettings.matomoSiteKit || {};
  if (!queue) {
    return;
  }

  document.addEventListener('click', ({ target }) => {
    const link =
      target instanceof Element &&
      target.closest('a[href^="mailto:" i], a[href^="tel:" i]');
    if (!link) {
      return;
    }
    const channel = link.protocol === 'tel:' ? 'phone' : 'email';
    window[queue] = window[queue] || [];
    window[queue].push(
      queue === '_paq'
        ? ['trackEvent', 'Contact', `Click ${channel}`, `click_${channel}`]
        : { event: `click_${channel}` },
    );
  });
})(document, drupalSettings);
