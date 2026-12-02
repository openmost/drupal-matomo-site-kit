/**
 * @file
 * Tracks the Drupal messages shown to visitors.
 */

((Drupal, drupalSettings, once) => {
  const track = (message, type, queue) => {
    const name = `view_${type}_message`;
    window[queue] = window[queue] || [];
    if (queue === '_paq') {
      const action = `View ${type} message`;
      window[queue].push(['trackEvent', 'Messages', action, name]);
      return;
    }
    // The title for screen readers and the close button are not the message.
    const copy = message.cloneNode(true);
    copy
      .querySelectorAll('.visually-hidden, button')
      .forEach((item) => item.remove());
    window[queue].push({
      event: name,
      message_text: copy.textContent.replace(/\s+/g, ' ').trim().slice(0, 255),
    });
  };

  // Messages may arrive after the page, from BigPipe or Ajax.
  Drupal.behaviors.matomoSiteKitMessages = {
    attach(context) {
      const { messages } = drupalSettings.matomoSiteKit || {};
      if (!messages) {
        return;
      }
      messages.types.forEach((type) => {
        const selector = `.messages--${type}, [data-drupal-message-type="${type}"]`;
        once('matomo-site-kit-message', selector, context).forEach(
          (message) => {
            if (!message.parentElement.closest(selector)) {
              track(message, type, messages.queue);
            }
          },
        );
      });
    },
  };
})(Drupal, drupalSettings, once);
