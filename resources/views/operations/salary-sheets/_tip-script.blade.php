{{-- Shared hover & click popover handler for `.sg-i` info icons across salary sheets and previews. --}}
<script>
(function ($) {
    if (!$ || window.__sgTipBound) return;
    window.__sgTipBound = true;

    let tip = null;
    const closeTip = () => {
        if (tip) tip.remove();
        tip = null;
        $('.sg-i.is-on').removeClass('is-on');
    };
    const openTip = ($button, pinned) => {
        closeTip();
        const box = $button.find('.sg-tipbox');
        if (!box.length) return;
        tip = $('<div class="sg-tip" role="tooltip"></div>').html(box.html()).appendTo(document.body);
        tip.data('pinned', pinned);
        const rect = $button[0].getBoundingClientRect();
        const width = tip.outerWidth();
        const left = Math.max(8, Math.min(rect.left + window.scrollX - 8, window.scrollX + document.documentElement.clientWidth - width - 8));
        tip.css({ left: left, top: rect.bottom + window.scrollY + 6 });
        $button.toggleClass('is-on', pinned);
    };

    $(document).on('mouseenter', '.sg-i', function () {
        if (tip && tip.data('pinned')) return;
        openTip($(this), false);
    });
    $(document).on('mouseleave', '.sg-i', function () {
        if (tip && !tip.data('pinned')) closeTip();
    });
    $(document).on('click', '.sg-i', function (event) {
        event.stopPropagation();
        const $button = $(this);
        if ($button.hasClass('is-on')) {
            closeTip();
            return;
        }
        openTip($button, true);
    });
    $(document).on('click', function (event) {
        if (!$(event.target).closest('.sg-tip, .sg-i').length) closeTip();
    });
    document.addEventListener('scroll', closeTip, true);
    window.__sgCloseTip = closeTip;
})(jQuery);
</script>
