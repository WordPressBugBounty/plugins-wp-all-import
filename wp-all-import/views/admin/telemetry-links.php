<?php
if (!defined('ABSPATH')) exit;
?>
<script>
(function (tags) {
    function decorate() {
        document.querySelectorAll('a[href]').forEach(function (anchor) {
            try {
                var url = new URL(anchor.href);
                if (!/^https?:$/.test(url.protocol) || !/^(www\.)?wpallimport\.com$/i.test(url.hostname)
                    || !/^\/(documentation|support|docs)(\/|$)/i.test(url.pathname)) return;
                Object.keys(tags).forEach(function (key) { url.searchParams.set(key, tags[key]); });
                if (anchor.href !== url.href) anchor.href = url.href;
            } catch (e) {}
        });
    }
    decorate();
    new MutationObserver(decorate).observe(document.body, {childList: true, subtree: true});
})(<?php echo wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
</script>
