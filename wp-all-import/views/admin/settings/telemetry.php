<?php
if (!defined('ABSPATH')) exit;
if (\Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry\Environment::isHostedDemo()) return;
?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="settings">
    <?php wp_nonce_field('pmxi-telemetry'); ?>
    <input type="hidden" name="action" value="pmxi_telemetry" />
    <input type="hidden" name="source" value="settings" />
    <h3><?php esc_html_e('Usage Tracking', 'wp-all-import'); ?></h3>
    <p><label for="pmxi-allow-usage-tracking"><input id="pmxi-allow-usage-tracking" name="allowed" type="checkbox" value="1" aria-describedby="pmxi-usage-description" <?php checked(\Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry\Client::get('wpai')->isAllowed()); ?> /> <?php esc_html_e('Allow Usage Tracking', 'wp-all-import'); ?></label></p>
    <p id="pmxi-usage-description" class="description"><?php esc_html_e('By allowing us to track usage data, we\'ll know which features, add-ons and import types to improve first.', 'wp-all-import'); ?> <?php esc_html_e('This setting applies to WP All Import and WP All Export.', 'wp-all-import'); ?></p>
    <p class="submit-buttons"><button type="submit" class="button button-primary"><?php esc_html_e('Save Settings', 'wp-all-import'); ?></button></p>
</form>
