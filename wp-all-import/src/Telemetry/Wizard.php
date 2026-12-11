<?php

namespace Wpai\Telemetry;

/** Per-user funnel state survives the wizard's session resets and import ID assignment. */
final class Wizard
{
    public static function viewed($client, $action, array $data, $editing = false)
    {
        if (!$client->isEnabled() || sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'get'
            || \PMXI_Plugin::is_ajax() || (function_exists('wp_doing_ajax') && wp_doing_ajax())
            || sanitize_key(wp_unslash($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || !get_current_user_id() || !current_user_can(\PMXI_Plugin::$capabilities)) {
            return;
        }
        // Preview/evaluation endpoints must never enter a funnel or create state.
        if (!in_array($action, ['index', 'element', 'template', 'options', 'confirm', 'process'], true)) {
            return;
        }

        $session = \PMXI_Plugin::$session;
        if ($session && $session->get('is_preview')) {
            return;
        }
        $import = [];
        foreach (['import', 'update_previous', 'reimported_import'] as $key) {
            if (isset($data[$key]) && is_object($data[$key])) {
                if (!empty($data[$key]->is_preview)) {
                    return;
                }
                if (!$data[$key]->isEmpty()) {
                    $import = $data[$key]->toArray();
                    break;
                }
            }
        }

        // An upload page starts with no source selected. Do not reuse stale session data.
        // Delegated edit screens use their saved import, not a different wizard's session.
        if ($action !== 'index' && !$editing && $session) {
            $source = $session->get('source', []);
            $options = $session->get('options', []);
            $import['type'] = isset($source['type']) ? $source['type'] : ($import['type'] ?? '');
            $savedOptions = isset($import['options']) && is_array($import['options']) ? $import['options'] : [];
            $import['options'] = (is_array($options) ? $options : []) + $savedOptions;
            if (empty($import['options']['custom_type'])) {
                $import['options']['custom_type'] = $session->get('custom_type');
            }
            if (empty($import['id'])) {
                $import['id'] = $session->get('import_id', $session->get('update_previous', 0));
            }
        }

        $id = isset($import['id']) ? (int) $import['id'] : 0;
        $key = 'wpai_telemetry_wizard_' . get_current_user_id();
        $state = get_transient($key);
        $valid = is_array($state) && isset($state['id'], $state['wizard'], $state['seen'])
            && is_string($state['id']) && preg_match('/^[a-f0-9]{32}$/D', $state['id'])
            && in_array($state['wizard'], ['new', 'edit'], true) && is_array($state['seen']);
        $wizard = $editing || ($action === 'index' && $id > 0) ? 'edit' : 'new';

        // The bare New Import URL clears the source; explicit action=index links
        // navigate back within the same wizard. Consecutive reloads keep their ID.
        $navigationAction = isset($_GET['action']) && is_string($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation selects per-user funnel state; consent is separately nonce-protected.
        $restart = $action === 'index' && $valid && (
            $state['wizard'] !== $wizard || isset($state['seen']['process'])
            || (empty($navigationAction) && count($state['seen']) > (isset($state['seen']['index']) ? 1 : 0))
        );
        if (!$valid || $restart || ($editing && $state['wizard'] !== 'edit')
            || ($id > 0 && !empty($state['import_id']) && $id !== $state['import_id'])) {
            $state = ['id' => bin2hex(random_bytes(16)), 'wizard' => $wizard, 'seen' => []];
        }
        if ($id > 0) {
            $state['import_id'] = $id;
        }
        if (isset($state['seen'][$action])) {
            return;
        }

        $props = Events::wizardStep($action, $state['id'], $state['wizard'], $import);
        if ($client->track('import_wizard_step_viewed', $props, [], null, 'wizard:' . $state['id'] . ':' . $action)) {
            $state['seen'][$action] = true;
            // One small, expiring set per user; no source data or user identity in the event.
            set_transient($key, $state, 2 * 60 * 60);
        }
    }
}
