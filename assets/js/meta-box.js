/* Graph'in SEO Bridge — encadré « SEO Graph'in » : compteurs, aperçu Google, choix de l'image de partage. */
(function ($) {
    'use strict';

    $(function () {
        var $box = $('#gsb-meta');
        if (!$box.length) {
            return;
        }

        var $title = $('#gsb_meta_title');
        var $desc = $('#gsb_meta_desc');
        var $serpTitle = $('#gsb_serp_title');
        var $serpDesc = $('#gsb_serp_desc');
        var autoTitle = $serpTitle.text();
        var autoDesc = $serpDesc.text();

        function updateCount($field) {
            var $count = $box.find('.gsb-count[data-for="' + $field.attr('id') + '"]');
            var max = parseInt($count.data('max'), 10);
            var len = $field.val().length;
            $count.text(len + ' / ' + max).toggleClass('is-over', len > max);
        }

        function updateSerp() {
            $serpTitle.text($title.val() || autoTitle);
            $serpDesc.text($desc.val() || autoDesc);
        }

        $title.add($desc).on('input', function () {
            updateCount($(this));
            updateSerp();
        });
        updateCount($title);
        updateCount($desc);

        var frame;
        $('#gsb_og_image_pick').on('click', function (e) {
            e.preventDefault();
            if (frame) {
                frame.open();
                return;
            }
            frame = wp.media({
                title: 'Image de partage',
                button: { text: 'Utiliser cette image' },
                library: { type: 'image' },
                multiple: false
            });
            frame.on('select', function () {
                var att = frame.state().get('selection').first().toJSON();
                var url = (att.sizes && att.sizes.medium) ? att.sizes.medium.url : att.url;
                $('#gsb_og_image').val(att.id);
                $('#gsb_og_image_preview').html($('<img>', { src: url, alt: '' }));
                $('#gsb_og_image_clear').show();
            });
            frame.open();
        });

        $('#gsb_og_image_clear').on('click', function (e) {
            e.preventDefault();
            $('#gsb_og_image').val('0');
            $('#gsb_og_image_preview').empty();
            $(this).hide();
        });
    });
})(jQuery);
