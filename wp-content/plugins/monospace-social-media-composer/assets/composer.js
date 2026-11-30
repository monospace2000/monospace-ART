/* Social > New post: media library, live preview and character count. The server checks everything again on send. */
jQuery(function ($) {
    var $form = $('#msmc-form');
    if (!$form.length) return;
    var max = +$form.data('max'), maxImages = +$form.data('images');
    var $list = $('#msmc-images'), template = document.getElementById('msmc-image-row');
    var segmenter = window.Intl && Intl.Segmenter ? new Intl.Segmenter() : null;
    var frame, sending = false;

    function length(s) {
        return segmenter ? Array.from(segmenter.segment(s)).length : Array.from(s).length;
    }
    function label(url) {
        return url.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/+$/, '');
    }
    // The same rule as MSMC_Bluesky::compose(): the link on its own paragraph unless the text already holds it
    function composed() {
        var text = $('#msmc-text').val().replace(/\r\n?/g, '\n').trim();
        var link = $('#msmc-link').val().trim();
        if (link && text.toLowerCase().indexOf(label(link).toLowerCase()) === -1) text += (text ? '\n\n' : '') + label(link);
        return text;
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
    function problems() {
        var out = [], text = composed(), $rows = $list.children();
        if (!text && !$rows.length) out.push('The post is empty.');
        if (length(text) > max) out.push('Too long for Bluesky.');
        $rows.each(function (i) {
            if (!$(this).find('textarea').val().trim()) out.push('Picture ' + (i + 1) + ' has no alt text.');
        });
        return out;
    }
    function update() {
        var text = composed(), n = length(text);
        paint($('.msmc-preview-text')[0], text);
        $('.msmc-count').text(n + ' of ' + max + ' characters').toggleClass('is-over', n > max);
        var $images = $('.msmc-preview-images').empty();
        $list.find('img').each(function () { $('<img alt="">').attr('src', this.getAttribute('src')).appendTo($images); });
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
    $list.on('click', '.msmc-remove', function () { $(this).closest('li').remove(); update(); });
    $form.on('input', 'textarea, input[type="url"]', update);

    $form.on('submit', function (e) {
        var button = e.originalEvent && e.originalEvent.submitter;
        var send = !!button && button.value === 'send';
        if (sending) { e.preventDefault(); return; }
        if (send) {
            var found = problems();
            if (found.length) { e.preventDefault(); window.alert(found.join('\n')); return; }
            if (!window.confirm('Post this to Bluesky now? It will be public.')) { e.preventDefault(); return; }
        }
        sending = true;
        // The button's name and value are lost when it is disabled, so carry the choice in a field
        $('<input type="hidden" name="do">').val(send ? 'send' : 'draft').appendTo($form);
        $('.msmc-actions .button').prop('disabled', true);
        $('.msmc-busy').prop('hidden', false).children().last().text(send ? 'Posting to Bluesky…' : 'Saving…');
    });
    // Coming back with the Back button: usable again
    $(window).on('pageshow', function (e) {
        if (!e.originalEvent.persisted) return;
        sending = false;
        $form.find('input[type="hidden"][name="do"]').remove();
        $('.msmc-actions .button').prop('disabled', false).filter('[data-ready="0"]').prop('disabled', true);
        $('.msmc-busy').prop('hidden', true);
    });

    update();
});
