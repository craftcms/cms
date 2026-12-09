(function ($) {
  /** global: Craft */
  /** global: Garnish */
  Craft.FeedWidget = Garnish.Base.extend({
    $widget: null,
    resizeObserver: null,

    /**
     * @param {number} widgetId
     * @param {string} [url] The feed's URL, when it needs to be fetched.
     * @param {number} [limit]
     * @param {boolean} [stale] Whether the widget shows a cached feed that
     *   predates summaries and images, which stays if fetching it fails.
     */
    init: function (widgetId, url, limit, stale) {
      this.$widget = $('#widget' + widgetId);

      // Each item's title and summary share four lines: titles take up to
      // two, and summaries the rest. CSS can't clamp across both once the
      // title is clamped too, so the titles' line counts are measured.
      this.resizeObserver = new ResizeObserver((entries) => {
        for (const {target} of entries) {
          this.clampSummary(target);
        }
      });

      if (!url || stale) {
        this.initItems();
      }

      if (!url) {
        return;
      }

      this.$widget.addClass('loading');

      // Get the feed data
      axios
        .get('https://feed-proxy.craftcms.com/', {
          params: {
            url: url,
          },
        })
        .then((response) => {
          this.$widget.removeClass('loading');
          const $list = this.$widget.find('ol');
          $list.attr('dir', response.data.direction);
          // Filter out any invalid links
          response.data.items = (response.data.items || []).filter((item) =>
            this.isHttpUrl(item.permalink)
          );
          $list.empty();
          response.data.items.slice(0, limit).forEach((item) => {
            $list.append(this.itemHtml(item));
          });
          this.initItems();

          // Now cache the data
          Craft.sendActionRequest('POST', 'dashboard/cache-feed-data', {
            data: {
              url: url,
              data: response.data,
            },
          });
        })
        .catch(() => {
          this.$widget.removeClass('loading');
          if (!stale) {
            Craft.cp.displayError(Craft.t('app', 'Could not load the feed'));
          }
        });
    },

    isHttpUrl: function (value) {
      return typeof value === 'string' && /^https?:\/\//i.test(value);
    },

    itemHtml: function (item) {
      const $item = $('<li/>', {class: 'widget__list-item feed-item'});
      const $text = $('<div/>', {class: 'feed-item-text'}).appendTo($item);
      $('<a/>', {
        class: 'feed-item-title',
        href: item.permalink,
        target: '_blank',
        rel: 'noopener',
        text: item.title,
      }).appendTo($text);

      const summary =
        typeof item.summary === 'string' ? item.summary.trim() : '';

      if (item.date || summary) {
        const $summary = $('<p/>', {class: 'feed-item-summary'}).appendTo(
          $text
        );

        if (item.date) {
          $('<time/>', {
            datetime: item.date,
            text: Craft.formatDate(item.date),
          }).appendTo($summary);
        }

        if (item.date && summary) {
          $summary.append(
            '<span class="feed-item-separator" aria-hidden="true">·</span><span class="visually-hidden">, </span>'
          );
        }

        $summary.append(document.createTextNode(summary));
      }

      if (this.isHttpUrl(item.image)) {
        $('<img/>', {
          class: 'feed-item-image',
          src: item.image,
          alt: '',
          width: 80,
          height: 80,
          loading: 'lazy',
          referrerpolicy: 'no-referrer',
        }).appendTo($item);
      }

      return $item;
    },

    initItems: function () {
      for (const img of this.$widget.find('.feed-item-image')) {
        // Images that fail to load are left out
        if (img.complete && img.naturalWidth === 0) {
          img.remove();
        } else {
          img.addEventListener('error', () => img.remove());
        }
      }

      for (const title of this.$widget.find('.feed-item-title')) {
        this.resizeObserver.observe(title);
      }
    },

    clampSummary: function (title) {
      const summary = title.parentNode.querySelector('.feed-item-summary');

      if (!summary) {
        return;
      }

      const lineHeight = parseFloat(getComputedStyle(title).lineHeight);
      const titleLines =
        lineHeight > 0
          ? Math.max(1, Math.round(title.offsetHeight / lineHeight))
          : 1;
      summary.style.setProperty(
        '--feed-summary-lines',
        String(4 - Math.min(titleLines, 2))
      );
    },
  });
})(jQuery);
