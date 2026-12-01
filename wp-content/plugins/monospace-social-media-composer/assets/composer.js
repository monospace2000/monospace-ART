/* Social > New post: media library, live preview and character count. The server checks everything again on send. */
jQuery(function ($) {
    var $form = $('#msmc-form');
    if (!$form.length) return;
    var max = +$form.data('max'), maxImages = +$form.data('images');
    var $list = $('#msmc-images'), template = document.getElementById('msmc-image-row');
    var segmenter = window.Intl && Intl.Segmenter ? new Intl.Segmenter() : null;
    var frame, sending = false, rewriting = false;
    var written = ''; // what the Shorten button last put in the box: replacing that needs no question

    function length(s) {
        return segmenter ? Array.from(segmenter.segment(s)).length : Array.from(s).length;
    }
    function label(url) {
        return url.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/+$/, '');
    }
    // The same rule as MSMC_Bluesky::compose(): the link on its own paragraph unless the text already holds it
    function composed(source) {
        var text = $(source || '#msmc-text').val().replace(/\r\n?/g, '\n').trim();
        var link = $('#msmc-link').val().trim();
        if (link && text.toLowerCase().indexOf(label(link).toLowerCase()) === -1) text += (text ? '\n\n' : '') + label(link);
        return text;
    }
    // What Bluesky gets: its own shorter text when there is one (msmc_text_for())
    function bluesky() {
        return composed($('#msmc-bsky').val().trim() ? '#msmc-bsky' : '#msmc-text');
    }
    function paint(el, text) {
        el.textContent = '';
        var re = /(https?:\/\/\S+|(?:[a-z0-9\-]+\.)+(?:com|net|org|art|edu|gov|io|nyc|co|us|nl|social|app)\b(?:\/\S*)?|[#＃](?!\d+(?:\s|$))[^\s#＃]+)/gi, at = 0, m;
        while ((m = re.exec(text))) {
            var hit = m[0].replace(/[.,;:!?'")\]’”]+$/, '');
            el.appendChild(document.createTextNode(text.slice(at, m.index)));
            var span = document.createElement('span');
            span.textContent = hit;
            el.appendChild(span);
            at = m.index + hit.length;
            re.lastIndex = Math.max(at, m.index + 1);
        }
        el.appendChild(document.createTextNode(text.slice(at)));
    }
    // The same rule as MSMC_Facebook::message(): the link joins the text only when there are pictures (else it is a card)
    function facebook() {
        var text = $('#msmc-text').val().replace(/\r\n?/g, '\n').trim();
        var link = $('#msmc-link').val().trim();
        if (link && $list.children().length && text.toLowerCase().indexOf(label(link).toLowerCase()) === -1) text += (text ? '\n\n' : '') + link;
        return text;
    }
    // The same rule as MSMC_Instagram::message(): the address goes into the caption as it is
    function instagram() {
        var text = $('#msmc-text').val().replace(/\r\n?/g, '\n').trim();
        var link = $('#msmc-link').val().trim();
        if (link && text.toLowerCase().indexOf(label(link).toLowerCase()) === -1) text += (text ? '\n\n' : '') + link;
        return text;
    }
    // Every picture whole, in the shape of the first (kept between 4:5 and 1.91:1), as MSMC_Instagram::frame() sends it
    function frames() {
        var $box = $('.msmc-frames').empty(), $imgs = $list.find('img'), notes = [];
        if ($('#msmc-link').val().trim()) notes.push('Instagram shows the address but doesn’t make it clickable.');
        var first = $imgs[0];
        if (first && first.naturalWidth) {
            var ratio = Math.min(1.91, Math.max(0.8, first.naturalWidth / first.naturalHeight)), bordered = false;
            $imgs.each(function () {
                if (!this.naturalWidth) return;
                if (Math.abs(this.naturalWidth / this.naturalHeight / ratio - 1) > 0.01) bordered = true;
                $('<div>').css('aspect-ratio', String(ratio)).append($('<img alt="">').attr('src', this.getAttribute('src'))).appendTo($box);
            });
            if (bordered) notes.push('White borders are added where a picture doesn’t fit the shape, so nothing is cut off.' + ($imgs.length > 1 ? ' All pictures take the shape of the first.' : ''));
        }
        $('.msmc-note').text(notes.join(' ')).prop('hidden', !notes.length);
    }
    // Ticked services; a sent post has no ticks left to look at
    function chosen() {
        return $form.find('input[name="to[]"]:checked').map(function () { return this.value; }).get();
    }
    function problems() {
        var out = [], text = composed(), $rows = $list.children(), to = chosen();
        if (!text && !$rows.length) out.push('The post is empty.');
        if (to.indexOf('instagram') > -1 && !$rows.length) out.push('Instagram needs at least one picture (or untick Instagram).');
        if (to.indexOf('instagram') > -1 && length(instagram()) > 2200) out.push('Too long for Instagram (2,200 characters).');
        if (to.indexOf('bluesky') > -1 && length(bluesky()) > max) out.push('Too long for Bluesky: write a shorter text for it, or untick Bluesky.');
        $rows.each(function (i) {
            if (!$(this).find('textarea').val().trim()) out.push('Picture ' + (i + 1) + ' has no alt text.');
        });
        return out;
    }
    function update() {
        var text = composed(), short = bluesky(), n = length(short), to = chosen();
        paint($('[data-platform="bluesky"] .msmc-preview-text')[0], short);
        // The box for a shorter text appears when the text is too long for Bluesky, and stays while it holds something
        // (not while Bluesky is unticked; before it is connected, drafts still get the box)
        var $tick = $form.find('input[name="to[]"][value="bluesky"]');
        var wanted = (!$tick.length || $tick.prop('disabled') || $tick.prop('checked')) && (length(text) > max || !!$('#msmc-bsky').val());
        $('.msmc-short-text').prop('hidden', !wanted && !$('#msmc-bsky').is(':focus'));
        $('#msmc-shorten').prop('hidden', length(composed('#msmc-text')) <= max).text($('#msmc-bsky').val().trim() ? 'Shorten again' : 'Shorten for Bluesky');
        $('.msmc-bsky-count').text(n + ' of ' + max + ' characters').toggleClass('is-over', n > max);
        paint($('[data-platform="facebook"] .msmc-preview-text')[0], facebook());
        paint($('[data-platform="instagram"] .msmc-preview-text')[0], instagram());
        frames();
        // Only the ticked services' previews; with nothing to tick (or a sent post), all of them
        $('.msmc-block').each(function () { this.hidden = to.length > 0 && to.indexOf(this.getAttribute('data-platform')) === -1; });
        $('.msmc-count').text(n + ' of ' + max + ' characters').toggleClass('is-over', n > max);
        var $images = $('.msmc-preview-images').empty();
        $images.each(function () {
            var box = this;
            $list.find('img').each(function () { $('<img alt="">').attr('src', this.getAttribute('src')).appendTo(box); });
        });
        var found = problems(), $p = $('.msmc-problems').empty();
        // An empty form is not a mistake yet
        if (text || $list.children().length) found.forEach(function (t) { $('<li>').text(t).appendTo($p); });
        $('#msmc-add').prop('disabled', $list.children().length >= maxImages);
    }

    function add(image) {
        if ($list.children().length >= maxImages) return;
        if ($list.find('input[value="' + image.id + '"]').length) return;
        var $row = $(template.content.firstElementChild.cloneNode(true));
        var sizes = image.sizes || {};
        $row.find('input').val(image.id);
        $row.find('img').attr('src', (sizes.medium || sizes.full || image).url);
        $row.find('textarea').val(image.alt || '');
        $row.find('img').on('load', update); // the Instagram preview needs the picture's shape
        $list.append($row);
    }

    $('#msmc-add').on('click', function () {
        if (!frame) {
            frame = wp.media({ title: 'Pictures for this post', button: { text: 'Add to post' }, library: { type: 'image' }, multiple: 'add' });
            frame.on('open', function () { frame.state().get('selection').reset(); });
            frame.on('select', function () {
                frame.state().get('selection').toJSON().forEach(add);
                update();
            });
        }
        frame.open();
    });
    $('#msmc-shorten').on('click', function () {
        var $button = $(this), $box = $('#msmc-bsky'), $note = $('.msmc-rewrite-note');
        if ($box.val().trim() && $box.val() !== written && !window.confirm('Replace the shorter text you have now?')) return;
        rewriting = true;
        $button.prop('disabled', true);
        $box.prop('readonly', true);
        $('.msmc-rewriting').prop('hidden', false);
        $note.removeClass('is-error').text('');
        function done(error) {
            rewriting = false;
            $button.prop('disabled', false);
            $box.prop('readonly', false);
            $('.msmc-rewriting').prop('hidden', true);
            $note.toggleClass('is-error', !!error).text(error || 'Check it and change what you like. Nothing has been posted.');
            update();
        }
        $.ajax({ url: window.ajaxurl, method: 'POST', timeout: 150000, data: { action: 'msmc_shorten', _ajax_nonce: $form.find('input[name="_wpnonce"]').val(), text: $('#msmc-text').val(), link: $('#msmc-link').val().trim() } })
            .done(function (r) {
                if (!r || !r.success) return done((r && r.data) || 'The rewrite did not work. Try again.');
                written = r.data;
                $box.val(written);
                done();
            })
            .fail(function () { done('Could not reach the site. Try again.'); });
    });
    $list.on('click', '.msmc-remove', function () { $(this).closest('li').remove(); update(); });
    $form.on('input', 'textarea, input[type="url"]', update);
    $form.on('change', 'input[name="to[]"]', update);

    $form.on('submit', function (e) {
        var button = e.originalEvent && e.originalEvent.submitter;
        var send = !!button && button.value === 'send';
        if (sending) { e.preventDefault(); return; }
        if (rewriting) { e.preventDefault(); window.alert('The shorter text is still being written.'); return; }
        var names = $form.find('input[name="to[]"]:checked').map(function () { return $(this).data('name'); }).get().join(', ').replace(/, ([^,]+)$/, ' and $1');
        if (send) {
            // A sent post can't be edited, so only the server checks it again
            var found = !names ? ['Tick at least one service.'] : (+$form.data('sent') ? [] : problems());
            if (found.length) { e.preventDefault(); window.alert(found.join('\n')); return; }
            if (!window.confirm('Post this to ' + names + ' now? It will be public.')) { e.preventDefault(); return; }
        }
        sending = true;
        // The button's name and value are lost when it is disabled, so carry the choice in a field
        $('<input type="hidden" name="do">').val(send ? 'send' : 'draft').appendTo($form);
        $('.msmc-actions .button').prop('disabled', true);
        $('.msmc-busy').prop('hidden', false).children().last().text(send ? 'Posting to ' + names + '…' : 'Saving…');
    });
    // Coming back with the Back button: usable again
    $(window).on('pageshow', function (e) {
        if (!e.originalEvent.persisted) return;
        sending = false;
        $form.find('input[type="hidden"][name="do"]').remove();
        $('.msmc-actions .button').prop('disabled', false).filter('[data-ready="0"]').prop('disabled', true);
        $('.msmc-busy').prop('hidden', true);
    });

    $list.find('img').on('load', update);
    update();

    // Opened while a Post is still running: ask until it is done, then show the result
    var $running = $('#msmc-sending');
    function ask() {
        $.ajax({ url: window.ajaxurl, timeout: 30000, data: { action: 'msmc_busy', post: $running.data('post'), _ajax_nonce: $form.find('input[name="_wpnonce"]').val() } })
            .done(function (r) {
                if (r && r.success && !r.data) { window.location.href = $running.data('url'); return; }
                if (r && r.success) $running.find('strong').text(r.data);
                window.setTimeout(ask, 4000);
            })
            .fail(function () { window.setTimeout(ask, 10000); });
    }
    if ($running.length) window.setTimeout(ask, 4000);
});
