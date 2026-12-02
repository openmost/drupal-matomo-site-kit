/**
 * @file
 * Sends the ecommerce messages of the page, and the clicks on products.
 *
 * Any link or block becomes a promotion with these attributes, the first one is
 * enough: data-matomo-promotion (name), data-matomo-promotion-id,
 * data-matomo-creative (name of the visual), data-matomo-slot (its position).
 */

((Drupal, drupalSettings, once) => {
  const selections = new Map();

  const push = (queue, messages) => {
    window[queue] = window[queue] || [];
    messages.forEach((message) => window[queue].push(message));
  };

  const pushPromotion = (event, { dataset }) =>
    push(drupalSettings.matomoSiteKit.commerce.queue, [
      { ecommerce: null },
      {
        event,
        ecommerce: {
          promotion_id: dataset.matomoPromotionId || dataset.matomoPromotion,
          promotion_name: dataset.matomoPromotion,
          creative_name: dataset.matomoCreative,
          creative_slot: dataset.matomoSlot,
        },
      },
    ]);

  // A promotion is seen when half of it is on the screen.
  const observer = new IntersectionObserver(
    (entries) =>
      entries
        .filter(({ isIntersecting }) => isIntersecting)
        .forEach(({ target }) => {
          observer.unobserve(target);
          pushPromotion('view_promotion', target);
        }),
    { threshold: 0.5 },
  );

  // Ajax and BigPipe add lists and messages to the page.
  Drupal.behaviors.matomoSiteKitCommerce = {
    attach(context) {
      const { commerce: settings } = drupalSettings.matomoSiteKit || {};
      if (!settings || !settings.queue) {
        return;
      }
      const { queue, promotions, lists = {}, messages = {} } = settings;
      // Nothing is sent twice.
      settings.lists = {};
      settings.messages = {};

      Object.values(lists).forEach(({ links, ecommerce }) => {
        push(queue, [
          { ecommerce: null },
          { event: 'view_item_list', ecommerce },
        ]);
        links.forEach((link, index) => {
          const { pathname } = new URL(link, window.location.href);
          selections.set(pathname, {
            ...ecommerce,
            items: [ecommerce.items[index]],
          });
        });
      });
      Object.values(messages).forEach((list) => push(queue, list));
      if (promotions) {
        once(
          'matomo-site-kit-promotion',
          '[data-matomo-promotion]',
          context,
        ).forEach((element) => observer.observe(element));
      }
    },
  };

  document.addEventListener('click', ({ target }) => {
    const link = target.closest('a[href]');
    if (!link) {
      return;
    }
    const promotion = link.closest('[data-matomo-promotion]');
    if (
      promotion &&
      (drupalSettings.matomoSiteKit?.commerce || {}).promotions
    ) {
      pushPromotion('select_promotion', promotion);
    }
    const ecommerce = selections.get(link.pathname);
    if (ecommerce) {
      push(drupalSettings.matomoSiteKit.commerce.queue, [
        { ecommerce: null },
        { event: 'select_item', ecommerce },
      ]);
    }
  });
})(Drupal, drupalSettings, once);
