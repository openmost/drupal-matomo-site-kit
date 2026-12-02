/**
 * @file
 * Tracks site search once the number of results is known.
 */

((drupalSettings) => {
  const { search, searchCount } = drupalSettings.matomoSiteKit || {};
  if (!search) {
    return;
  }
  const count = Number.isInteger(searchCount) ? searchCount : false;

  if (search.queue !== '_paq') {
    window[search.queue] = window[search.queue] || [];
    window[search.queue].push({
      event: 'search',
      search_term: search.keyword,
      search_category: search.category,
      search_total: count,
    });
    return;
  }

  const track = () => {
    window._paq = window._paq || [];
    window._paq.push([
      'trackSiteSearch',
      search.keyword,
      search.category,
      count,
    ]);
  };

  if (!search.wait) {
    track();
    return;
  }

  // A command pushed before the container creates its tracker would start
  // another tracker, without URL nor site, and the search would be lost.
  const trackWhenReady = () => {
    if (window.Matomo.getAsyncTrackers().length) {
      track();
      return;
    }
    let tracked = false;
    window.Matomo.on('TrackerAdded', () => {
      if (!tracked) {
        tracked = true;
        // The tag sets cookies and consent right after it adds the tracker.
        setTimeout(track);
      }
    });
  };

  if (window.Matomo && window.Matomo.getAsyncTrackers) {
    trackWhenReady();
  } else {
    window.matomoPluginAsyncInit = window.matomoPluginAsyncInit || [];
    window.matomoPluginAsyncInit.push(trackWhenReady);
  }
})(drupalSettings);
