/*
 * The layout editor when the layouts are stored by Exponential, which cannot take all changes from here yet.
 *
 * Loaded after the editor. Actions which are not available explain why, and a change which the server refuses shows
 * the reason instead of an error. A layout which cannot be opened says why and leads back to the list of layouts.
 */
(function () {
  'use strict';

  var Core = window.Core;
  if (!Core || !Core.$) { return; }

  var $ = Core.$;
  var refusals = [];
  var cannotOpen = '';

  var unavailable = [
    '.left-toolbar .js-open',
    '.left-toolbar .js-layout-mapper',
    '.collection-items[data-disabled="true"]',
  ].join(',');

  function meta(name) {
    var element = document.querySelector('meta[name="nglayouts-storage-' + name + '"]');

    return element ? element.content : '';
  }

  function show(message, onClose) {
    new Core.Modal({
      title: meta('title'),
      body: $('<p>').text(message).prop('outerHTML'),
      apply_text: 'OK',
      cancel_disabled: true,
      modal_options: { keyboard: false, backdrop: 'static' },
    }).on('apply', onClose || function () {}).open();
  }

  // Blocks and items cannot be dragged
  if ($.ui && $.ui.sortable) {
    $.ui.sortable.prototype._mouseCapture = function () { return false; };
  }

  document.addEventListener('click', function (event) {
    if (!event.target.closest || !event.target.closest(unavailable)) { return; }

    event.preventDefault();
    event.stopImmediatePropagation();
    show(meta('notice'));
  }, true);

  // The server answers with 422 and the reason when a change cannot be stored
  $(document).ajaxError(function (event, xhr, settings) {
    var message = xhr.status === 422 && xhr.responseJSON ? xhr.responseJSON.message : '';

    // The editor needs a draft. Without one it stays empty, and loading the page again would not change that
    if (settings.type === 'POST' && /\/layouts\/[\w-]+\/draft(\?|$)/.test(settings.url)) {
      message = message || { 403: meta('denied'), 404: meta('missing') }[xhr.status];
      if (message) { cannotOpen = message; }
    }

    if (message) { refusals.push(message); }
  });

  var displayErrors = Core.display_errors;

  Core.display_errors = function () {
    if (!refusals.length) { return displayErrors.apply(this, arguments); }

    var message = refusals[0];
    refusals = [];

    // The editor may already show the change, so the layout is loaded again
    show(message, function () {
      Core.should_navigate_away = true;

      if (cannotOpen) {
        window.location.assign(meta('layouts'));
      } else {
        window.location.reload();
      }
    });

    return true;
  };
}());
