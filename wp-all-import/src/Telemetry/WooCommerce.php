<?php

namespace Wpai\Telemetry;

final class WooCommerce
{
    private $client;
    private $runs = [];
    private $activeImport;
    private $createdVariations = [];
    private $registered = false;

    public function __construct($client)
    {
        $this->client = $client;
    }

    private function option($id)
    {
        return 'wpai_telemetry_woo_run_' . (int) $id;
    }

    private function eligible($import)
    {
        return $this->client->isEnabled() && function_exists('wc_get_product')
            && empty($import->is_preview)
            && in_array($import->options['custom_type'] ?? '', ['product', 'product_variation'], true);
    }

    /** The parent integration decides when a new run starts, never a processing hook. */
    public function watch($import, $number, $newRun)
    {
        try {
            $id = (int) $import->id;
            if (!$id || !$this->eligible($import)) {
                return;
            }
            $run = $this->runs[$id] ?? get_option($this->option($id), []);
            if ($newRun || !is_array($run) || (int) ($run['number'] ?? 0) !== $number) {
                $run = ['number' => $number, 'products_by_type' => [], 'variations_created' => 0];
                update_option($this->option($id), $run, false);
            }
            $this->runs[$id] = $run;
            if (!$this->registered) {
                add_action('pmxi_before_post_import', [$this, 'context']);
                add_action('pmxi_after_post_import', [$this, 'clearContext'], 99);
                add_action('pmxi_saved_post', [$this, 'saved']);
                add_action('wp_insert_post', [$this, 'inserted'], 10, 3);
                add_action('before_delete_post', [$this, 'deleted']);
                add_action('shutdown', [$this, 'persist']);
                $this->registered = true;
            }
        } catch (\Throwable $e) {
        }
    }

    public function context($id)
    {
        try {
            $this->clearContext();
            if ($this->client->isEnabled() && function_exists('wc_get_product') && isset($this->runs[(int) $id])) {
                $this->activeImport = (int) $id;
            }
        } catch (\Throwable $e) {
        }
    }

    public function clearContext()
    {
        $this->activeImport = null;
        $this->createdVariations = [];
    }

    public function saved($postId)
    {
        try {
            if (!$this->activeImport || !$this->client->isEnabled() || !function_exists('wc_get_product')) {
                return;
            }
            $product = wc_get_product($postId);
            // WooCommerce supplies the product class's registered type identifier.
            $type = $product ? sanitize_key($product->get_type()) : '';
            if ($type !== '') {
                $counts =& $this->runs[$this->activeImport]['products_by_type'];
                $counts[$type] = ($counts[$type] ?? 0) + 1;
            }
        } catch (\Throwable $e) {
        }
    }

    public function inserted($postId, $post, $update)
    {
        try {
            if ($this->activeImport && $this->client->isEnabled() && $update === false && $post->post_type === 'product_variation') {
                $this->runs[$this->activeImport]['variations_created']++;
                $this->createdVariations[(int) $postId] = true;
            }
        } catch (\Throwable $e) {
        }
    }

    public function deleted($postId)
    {
        try {
            // Rejected variations are inserted and deleted within the same record.
            if ($this->activeImport && $this->client->isEnabled() && isset($this->createdVariations[(int) $postId])) {
                $this->runs[$this->activeImport]['variations_created']--;
                unset($this->createdVariations[(int) $postId]);
            }
        } catch (\Throwable $e) {
        }
    }

    public function persist()
    {
        try {
            foreach ($this->runs as $id => $run) {
                if ($this->client->isEnabled() && function_exists('wc_get_product')) {
                    update_option($this->option($id), $run, false);
                } else {
                    $this->discard($id);
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /** Completion can arrive in a later request without any record processing. */
    public function properties($import, $number)
    {
        try {
            if (!$this->eligible($import)) {
                return [];
            }
            $id = (int) $import->id;
            $run = $this->runs[$id] ?? get_option($this->option($id), []);
            if (is_array($run) && (int) ($run['number'] ?? 0) === $number) {
                return Events::woocommerce($run);
            }
        } catch (\Throwable $e) {
        }
        return [];
    }

    public function discard($id)
    {
        try {
            $id = (int) $id;
            unset($this->runs[$id]);
            delete_option($this->option($id));
            if ($this->activeImport === $id) {
                $this->clearContext();
            }
            if (!$this->runs && $this->registered) {
                remove_action('pmxi_before_post_import', [$this, 'context']);
                remove_action('pmxi_after_post_import', [$this, 'clearContext'], 99);
                remove_action('pmxi_saved_post', [$this, 'saved']);
                remove_action('wp_insert_post', [$this, 'inserted']);
                remove_action('before_delete_post', [$this, 'deleted']);
                remove_action('shutdown', [$this, 'persist']);
                $this->registered = false;
            }
        } catch (\Throwable $e) {
        }
    }
}
