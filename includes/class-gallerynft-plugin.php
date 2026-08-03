<?php

if (!defined('ABSPATH')) {
    exit;
}

final class GalleryNFT_Plugin
{
    private const SETTINGS_OPTION = 'gallerynft_wp_settings';
    private const REFERENCES_OPTION = 'gallerynft_wp_references';

    private static ?self $instance = null;

    public static function instance(): self
    {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'handle_admin_posts']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('wp_ajax_gallerynft_clear_cache', [$this, 'ajax_clear_cache']);
        add_action('wp_ajax_gallerynft_resolve_objkt', [$this, 'ajax_resolve_objkt']);
        add_action('wp_ajax_gallerynft_save_default_contract', [$this, 'ajax_save_default_contract']);
        add_action('wp_ajax_gallerynft_save_reference', [$this, 'ajax_save_reference']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_assets']);
        add_action('rest_api_init', [$this, 'register_rest_routes']);
        add_filter('rest_pre_serve_request', [$this, 'serve_raw_media_response'], 10, 4);
        add_shortcode('gallerynft', [$this, 'shortcode']);
    }

    public function admin_menu(): void
    {
        add_menu_page(
            'GalleryNFT',
            'GalleryNFT',
            'manage_options',
            'gallerynft',
            [$this, 'render_admin_page'],
            'dashicons-format-gallery',
            58
        );
    }

    public function enqueue_admin_assets(string $hook): void
    {
        if ($hook !== 'toplevel_page_gallerynft') {
            return;
        }
        wp_enqueue_style('gallerynft-admin', GALLERYNFT_WP_URL . 'assets/admin.css', [], GALLERYNFT_WP_VERSION);
        wp_enqueue_script('gallerynft-admin', GALLERYNFT_WP_URL . 'assets/admin.js', [], GALLERYNFT_WP_VERSION, true);
        wp_localize_script('gallerynft-admin', 'GalleryNFTAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('gallerynft_ajax'),
            'settings' => $this->settings(),
        ]);
    }

    public function enqueue_frontend_assets(): void
    {
        wp_register_style('gallerynft-frontend', GALLERYNFT_WP_URL . 'assets/frontend.css', [], GALLERYNFT_WP_VERSION);
    }

    public function handle_admin_posts(): void
    {
        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        $action = sanitize_key($_POST['gallerynft_action'] ?? '');
        if (!$action) {
            return;
        }
        check_admin_referer('gallerynft_admin');

        if ($action === 'save_settings') {
            update_option(self::SETTINGS_OPTION, [
                'rpc_url' => esc_url_raw((string) ($_POST['rpc_url'] ?? '')),
                'alchemy_api_key' => sanitize_text_field((string) ($_POST['alchemy_api_key'] ?? '')),
                'chain_id' => sanitize_text_field((string) ($_POST['chain_id'] ?? '11155111')),
                'factory_address' => sanitize_text_field((string) ($_POST['factory_address'] ?? '')),
                'default_contract' => sanitize_text_field((string) ($_POST['default_contract'] ?? '')),
                'evm_rpc_1' => esc_url_raw((string) ($_POST['evm_rpc_1'] ?? '')),
                'evm_rpc_11155111' => esc_url_raw((string) ($_POST['evm_rpc_11155111'] ?? '')),
                'evm_rpc_8453' => esc_url_raw((string) ($_POST['evm_rpc_8453'] ?? '')),
                'evm_rpc_137' => esc_url_raw((string) ($_POST['evm_rpc_137'] ?? '')),
                'evm_rpc_2741' => esc_url_raw((string) ($_POST['evm_rpc_2741'] ?? '')),
                'layout_mode' => sanitize_key((string) ($_POST['layout_mode'] ?? 'bootstrap')),
                'cache_ttl' => max(60, (int) ($_POST['cache_ttl'] ?? 600)),
                'allow_interactive_media' => !empty($_POST['allow_interactive_media']) ? '1' : '0',
                'allow_data_media' => !empty($_POST['allow_data_media']) ? '1' : '0',
                'use_media_proxy' => !empty($_POST['use_media_proxy']) ? '1' : '0',
            ]);
            $this->redirect_with_notice('settings_saved');
        }

        if ($action === 'validate_contract') {
            $settings = $this->settings();
            $contract = sanitize_text_field((string) ($_POST['contract'] ?? $settings['default_contract']));
            $result = $this->validate_contract($this->gallery_rpc_url($settings), $contract);
            set_transient('gallerynft_validation_result', $result, 5 * MINUTE_IN_SECONDS);
            $this->redirect_with_notice($result['ok'] ? 'contract_valid' : 'contract_invalid');
        }

        if ($action === 'add_reference') {
            $references = $this->references();
            $id = sanitize_key((string) ($_POST['reference_id'] ?? ''));
            if (!$id) {
                $id = 'gallery_' . wp_generate_password(8, false, false);
            }
            $references[$id] = [
                'id' => $id,
                'label' => sanitize_text_field((string) ($_POST['label'] ?? '')),
                'contract' => sanitize_text_field((string) ($_POST['contract'] ?? '')),
                'token_id' => sanitize_text_field((string) ($_POST['token_id'] ?? '')),
                'layout' => sanitize_key((string) ($_POST['layout'] ?? 'bootstrap')),
            ];
            update_option(self::REFERENCES_OPTION, $references);
            $this->redirect_with_notice('reference_saved');
        }

        if ($action === 'delete_reference') {
            $references = $this->references();
            $id = sanitize_key((string) ($_POST['reference_id'] ?? ''));
            unset($references[$id]);
            foreach ($references as $key => $reference) {
                if (isset($reference['id']) && sanitize_key((string) $reference['id']) === $id) {
                    unset($references[$key]);
                }
            }
            update_option(self::REFERENCES_OPTION, $references);
            $this->redirect_with_notice('reference_deleted');
        }

        if ($action === 'clear_cache') {
            $this->clear_reference_cache();
            $this->redirect_with_notice('cache_cleared');
        }
    }

    public function render_admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = $this->settings();
        $references = $this->references();
        $edit_reference_id = sanitize_key((string) ($_GET['gallerynft_edit_reference'] ?? ''));
        $edit_reference = $edit_reference_id ? ($references[$edit_reference_id] ?? null) : null;
        $tab = sanitize_key((string) ($_GET['tab'] ?? ($edit_reference ? 'editor' : 'dashboard')));
        if (!in_array($tab, ['dashboard', 'settings', 'wallet', 'shortcodes', 'editor'], true)) {
            $tab = 'dashboard';
        }
        ?>
        <div class="wrap gallerynft-admin">
            <h1>GalleryNFT</h1>
            <p class="description">
                Create gallery collections, mint galleries, add NFTs, and copy WordPress shortcodes.
            </p>

            <?php if (!empty($_GET['gallerynft_notice'])) : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html($this->notice_text((string) $_GET['gallerynft_notice'])); ?></p></div>
            <?php endif; ?>
            <?php $validation = get_transient('gallerynft_validation_result'); ?>
            <?php if (is_array($validation)) : ?>
                <div class="notice <?php echo !empty($validation['ok']) ? 'notice-success' : 'notice-error'; ?> is-dismissible">
                    <p>
                        <strong>Contract validation:</strong>
                        <?php echo esc_html((string) ($validation['message'] ?? '')); ?>
                        <?php if (!empty($validation['name'])) : ?>
                            <?php echo esc_html(' ' . $validation['name'] . ' (' . ($validation['symbol'] ?? '') . ')'); ?>
                        <?php endif; ?>
                    </p>
                </div>
            <?php endif; ?>

            <nav class="nav-tab-wrapper gallerynft-tabs" aria-label="GalleryNFT admin sections">
                <?php foreach ([
                    'dashboard' => 'Dashboard',
                    'wallet' => 'Create',
                    'shortcodes' => 'Shortcodes',
                    'editor' => 'Edit Gallery',
                    'settings' => 'Settings',
                ] as $tab_key => $label) : ?>
                    <a class="nav-tab <?php echo $tab === $tab_key ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(add_query_arg([
                        'page' => 'gallerynft',
                        'tab' => $tab_key,
                    ], admin_url('admin.php'))); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>

            <?php if ($tab === 'dashboard') : ?>
                <section class="gallerynft-panel">
                    <h2>Dashboard</h2>
                    <div class="gallerynft-dashboard-cards">
                        <div class="gallerynft-dashboard-card">
                            <strong><?php echo esc_html((string) count($references)); ?></strong>
                            <span>saved gallery references</span>
                        </div>
                        <div class="gallerynft-dashboard-card">
                            <strong><?php echo $settings['default_contract'] ? esc_html($this->shorten((string) $settings['default_contract'])) : 'Not set'; ?></strong>
                            <span>default collection</span>
                        </div>
                        <div class="gallerynft-dashboard-card">
                            <strong><?php echo esc_html((string) ($settings['chain_id'] ?: 'Not set')); ?></strong>
                            <span>GalleryNFT chain ID</span>
                        </div>
                    </div>
                    <p>
                        <a class="button button-primary" href="<?php echo esc_url(add_query_arg(['page' => 'gallerynft', 'tab' => 'wallet'], admin_url('admin.php'))); ?>">Create collection or gallery</a>
                        <a class="button button-secondary" href="<?php echo esc_url(add_query_arg(['page' => 'gallerynft', 'tab' => 'shortcodes'], admin_url('admin.php'))); ?>">Manage shortcodes</a>
                        <a class="button button-secondary" href="<?php echo esc_url(add_query_arg(['page' => 'gallerynft', 'tab' => 'settings'], admin_url('admin.php'))); ?>">Settings</a>
                    </p>
                    <?php if ($references) : ?>
                        <h3>Recent saved galleries</h3>
                        <ul class="gallerynft-dashboard-list">
                            <?php foreach (array_slice($references, 0, 5) as $reference) : ?>
                                <li>
                                    <strong><?php echo esc_html($reference['label'] ?: $reference['id']); ?></strong>
                                    <code>[gallerynft id="<?php echo esc_attr($reference['id']); ?>"]</code>
                                    <a href="<?php echo esc_url(add_query_arg([
                                        'page' => 'gallerynft',
                                        'tab' => 'editor',
                                        'gallerynft_edit_reference' => $reference['id'],
                                    ], admin_url('admin.php'))); ?>">Edit items</a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <div class="gallerynft-grid <?php echo in_array($tab, ['settings', 'wallet'], true) ? '' : 'gallerynft-hidden'; ?>">
                <section class="gallerynft-panel <?php echo $tab === 'settings' ? '' : 'gallerynft-hidden'; ?>">
                    <h2>1. RPC + Contract Settings</h2>
                    <form method="post">
                        <?php wp_nonce_field('gallerynft_admin'); ?>
                        <input type="hidden" name="gallerynft_action" value="save_settings" />
                        <label>
                            <span>RPC URL</span>
                            <input type="url" name="rpc_url" value="<?php echo esc_attr($settings['rpc_url']); ?>" placeholder="Optional override, e.g. https://eth-sepolia.g.alchemy.com/v2/..." class="regular-text" />
                        </label>
                        <label>
                            <span>Alchemy API key</span>
                            <input type="password" name="alchemy_api_key" value="<?php echo esc_attr($settings['alchemy_api_key']); ?>" placeholder="Used to derive common Ethereum/Base/Polygon/Abstract RPC URLs" class="regular-text" autocomplete="off" />
                        </label>
                        <label>
                            <span>Chain ID</span>
                            <input type="text" name="chain_id" value="<?php echo esc_attr($settings['chain_id']); ?>" class="regular-text" />
                        </label>
                        <label>
                            <span>Factory contract address</span>
                            <input type="text" name="factory_address" value="<?php echo esc_attr($settings['factory_address']); ?>" placeholder="0x..." class="regular-text" />
                        </label>
                        <label>
                            <span>Default Gallery Collection Contract</span>
                            <input type="text" name="default_contract" value="<?php echo esc_attr($settings['default_contract']); ?>" placeholder="0x..." class="regular-text" />
                        </label>
                        <details>
                            <summary>NFT metadata RPCs by chain</summary>
                            <p class="description">
                                Optional overrides. If blank, the plugin derives Alchemy URLs from the API key, then falls back to the main RPC URL.
                            </p>
                            <label>
                                <span>Ethereum mainnet RPC (chain 1)</span>
                                <input type="url" name="evm_rpc_1" value="<?php echo esc_attr($settings['evm_rpc_1']); ?>" placeholder="https://eth-mainnet.g.alchemy.com/v2/..." class="regular-text" />
                            </label>
                            <label>
                                <span>Sepolia RPC (chain 11155111)</span>
                                <input type="url" name="evm_rpc_11155111" value="<?php echo esc_attr($settings['evm_rpc_11155111']); ?>" placeholder="https://eth-sepolia.g.alchemy.com/v2/..." class="regular-text" />
                            </label>
                            <label>
                                <span>Base RPC (chain 8453)</span>
                                <input type="url" name="evm_rpc_8453" value="<?php echo esc_attr($settings['evm_rpc_8453']); ?>" placeholder="https://base-mainnet.g.alchemy.com/v2/..." class="regular-text" />
                            </label>
                            <label>
                                <span>Polygon RPC (chain 137)</span>
                                <input type="url" name="evm_rpc_137" value="<?php echo esc_attr($settings['evm_rpc_137']); ?>" placeholder="https://polygon-mainnet.g.alchemy.com/v2/..." class="regular-text" />
                            </label>
                            <label>
                                <span>Abstract RPC (chain 2741)</span>
                                <input type="url" name="evm_rpc_2741" value="<?php echo esc_attr($settings['evm_rpc_2741']); ?>" placeholder="https://abstract-mainnet.g.alchemy.com/v2/... or https://api.mainnet.abs.xyz" class="regular-text" />
                            </label>
                        </details>
                        <label>
                            <span>Default frontend layout</span>
                            <select name="layout_mode">
                                <option value="bootstrap" <?php selected($settings['layout_mode'], 'bootstrap'); ?>>Bootstrap 5 cards</option>
                                <option value="plain" <?php selected($settings['layout_mode'], 'plain'); ?>>Plain/custom-template friendly</option>
                            </select>
                        </label>
                        <label>
                            <span>Shortcode cache TTL seconds</span>
                            <input type="number" name="cache_ttl" value="<?php echo esc_attr((string) $settings['cache_ttl']); ?>" min="60" step="60" class="regular-text" />
                        </label>
                        <label>
                            <span>
                                <input type="checkbox" name="allow_interactive_media" value="1" <?php checked($settings['allow_interactive_media'], '1'); ?> />
                                Allow sandboxed HTML/SVG interactive NFTs
                            </span>
                        </label>
                        <label>
                            <span>
                                <input type="checkbox" name="allow_data_media" value="1" <?php checked($settings['allow_data_media'], '1'); ?> />
                                Allow data URI media
                            </span>
                        </label>
                        <label>
                            <span>
                                <input type="checkbox" name="use_media_proxy" value="1" <?php checked($settings['use_media_proxy'], '1'); ?> />
                                Use WordPress streaming media proxy
                            </span>
                        </label>
                        <?php submit_button('Save settings'); ?>
                    </form>
                    <form method="post">
                        <?php wp_nonce_field('gallerynft_admin'); ?>
                        <input type="hidden" name="gallerynft_action" value="validate_contract" />
                        <input type="hidden" name="contract" value="<?php echo esc_attr($settings['default_contract']); ?>" />
                        <?php submit_button('Validate default contract', 'secondary', 'submit', false); ?>
                    </form>
                </section>

                <section class="gallerynft-panel <?php echo $tab === 'wallet' ? '' : 'gallerynft-hidden'; ?>">
                    <h2>2. Create Collection or Gallery</h2>
                    <p>
                        Wallet actions run in the admin browser. The plugin should never hold a private key. Add/remove/edit items from the Edit Gallery tab.
                    </p>
                    <button type="button" class="button button-secondary" id="gallerynft-connect-wallet">Connect wallet</button>
                    <span id="gallerynft-wallet-status" class="gallerynft-muted">Not connected</span>
                    <hr />
                    <div class="gallerynft-wallet-forms">
                        <fieldset>
                            <legend>Create Gallery Collection</legend>
                            <p class="description">A Gallery Collection is the ERC-721 contract that will hold one or more galleries.</p>
                            <label><span>Collection name</span><input type="text" id="gallerynft-create-collection-name" value="My On-Chain Galleries" /></label>
                            <label><span>Collection symbol</span><input type="text" id="gallerynft-create-collection-symbol" value="GALLERY" /></label>
                            <button type="button" class="button" id="gallerynft-create-collection">Create Gallery Collection</button>
                        </fieldset>

                        <fieldset>
                            <legend>Create Gallery</legend>
                            <p class="description">A Gallery is one ERC-721 token inside a Gallery Collection.</p>
                            <label><span>Gallery Collection Contract</span><input type="text" id="gallerynft-gallery-contract" value="<?php echo esc_attr($settings['default_contract']); ?>" placeholder="0x..." /></label>
                            <label><span>On-chain gallery title</span><input type="text" id="gallerynft-gallery-title" placeholder="Stored permanently in the GalleryNFT contract" /></label>
                            <label><span>On-chain gallery description</span><textarea id="gallerynft-gallery-description" rows="3" placeholder="Stored permanently in the GalleryNFT contract"></textarea></label>
                            <button type="button" class="button" id="gallerynft-create-gallery">Create Gallery</button>
                        </fieldset>
                    </div>
                    <p id="gallerynft-wallet-action-status" class="gallerynft-muted"></p>
                </section>
            </div>

            <section class="gallerynft-panel <?php echo $tab === 'shortcodes' ? '' : 'gallerynft-hidden'; ?>">
                <h2>3. Save Gallery Shortcode Reference</h2>
                <p class="description">
                    This saves a local WordPress reference only. It does not rename or edit the on-chain gallery.
                </p>
                <form method="post" class="gallerynft-reference-form">
                    <?php wp_nonce_field('gallerynft_admin'); ?>
                    <input type="hidden" name="gallerynft_action" value="add_reference" />
                    <label>
                        <span>Reference ID</span>
                        <input type="text" name="reference_id" placeholder="homepage_gallery" />
                    </label>
                    <label>
                        <span>WordPress admin label (local only)</span>
                        <input type="text" name="label" placeholder="Homepage slot, Artist page, etc." />
                    </label>
                    <label>
                        <span>Gallery Collection Contract</span>
                        <input type="text" name="contract" value="<?php echo esc_attr($settings['default_contract']); ?>" placeholder="0x..." />
                    </label>
                    <label>
                        <span>Gallery ID</span>
                        <input type="text" name="token_id" placeholder="1" />
                    </label>
                    <label>
                        <span>Layout</span>
                        <select name="layout">
                            <option value="bootstrap">Bootstrap 5</option>
                            <option value="plain">Plain</option>
                        </select>
                    </label>
                    <?php submit_button('Save reference', 'primary', 'submit', false); ?>
                </form>
            </section>

            <section class="gallerynft-panel <?php echo $tab === 'shortcodes' ? '' : 'gallerynft-hidden'; ?>">
                <h2>4. Saved Galleries</h2>
                <?php if (!$references) : ?>
                    <p>No gallery references saved yet.</p>
                <?php else : ?>
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th>Admin label</th>
                                <th>On-chain title</th>
                                <th>Contract</th>
                                <th>Gallery ID</th>
                                <th>Shortcode</th>
                                <th>Editor</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($references as $reference) : ?>
                                <?php $summary = $this->admin_gallery_summary($reference, $settings); ?>
                                <tr>
                                    <td><?php echo esc_html($reference['label'] ?: $reference['id']); ?></td>
                                    <td>
                                        <?php if ($summary['title']) : ?>
                                            <?php echo esc_html($summary['title']); ?>
                                            <?php if ($summary['description']) : ?>
                                                <span class="gallerynft-muted" title="<?php echo esc_attr($summary['description']); ?>">description</span>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span class="gallerynft-muted">Not loaded</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><code><?php echo esc_html($reference['contract']); ?></code></td>
                                    <td><?php echo esc_html($reference['token_id']); ?></td>
                                    <td><code>[gallerynft id="<?php echo esc_attr($reference['id']); ?>"]</code></td>
                                    <td>
                                        <a class="button button-secondary" href="<?php echo esc_url(add_query_arg([
                                            'page' => 'gallerynft',
                                            'tab' => 'editor',
                                            'gallerynft_edit_reference' => $reference['id'],
                                        ], admin_url('admin.php'))); ?>">Edit items</a>
                                    </td>
                                    <td>
                                        <form method="post">
                                            <?php wp_nonce_field('gallerynft_admin'); ?>
                                            <input type="hidden" name="gallerynft_action" value="delete_reference" />
                                            <input type="hidden" name="reference_id" value="<?php echo esc_attr($reference['id']); ?>" />
                                            <?php submit_button('Delete', 'delete', 'submit', false); ?>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <form method="post" style="margin-top: 12px;">
                    <?php wp_nonce_field('gallerynft_admin'); ?>
                    <input type="hidden" name="gallerynft_action" value="clear_cache" />
                    <?php submit_button('Clear GalleryNFT cache', 'secondary', 'submit', false); ?>
                </form>
            </section>

            <?php if ($tab === 'editor' && is_array($edit_reference)) : ?>
                <?php $this->render_admin_gallery_editor($edit_reference, $settings); ?>
            <?php elseif ($tab === 'editor') : ?>
                <section class="gallerynft-panel">
                    <h2>Edit Gallery</h2>
                    <?php if (!$references) : ?>
                        <p>No saved gallery references yet. Add one on the Shortcodes tab first.</p>
                    <?php else : ?>
                        <p>Select a saved gallery to edit its existing items.</p>
                        <div class="gallerynft-editor-picker">
                            <?php foreach ($references as $reference) : ?>
                                <a class="button button-secondary" href="<?php echo esc_url(add_query_arg([
                                    'page' => 'gallerynft',
                                    'tab' => 'editor',
                                    'gallerynft_edit_reference' => $reference['id'],
                                ], admin_url('admin.php'))); ?>">
                                    <?php echo esc_html($reference['label'] ?: $reference['id']); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_admin_gallery_editor(array $reference, array $settings): void
    {
        $contract = sanitize_text_field((string) ($reference['contract'] ?? ''));
        $token_id = sanitize_text_field((string) ($reference['token_id'] ?? ''));
        $gallery_rpc = $this->gallery_rpc_url($settings);
        ?>
        <section
            class="gallerynft-panel gallerynft-item-editor"
            data-gallerynft-editor
            data-contract="<?php echo esc_attr($contract); ?>"
            data-token-id="<?php echo esc_attr($token_id); ?>"
        >
            <h2>5. Edit Gallery</h2>
            <p class="description">
                Editing writes to the Gallery Collection Contract with your connected wallet. Thumbnails use the NFT image field, not animation_url.
            </p>
            <?php
            if (!$contract || !$token_id || !$gallery_rpc) {
                echo '<p class="gallerynft-error">Missing collection contract, gallery ID, or RPC configuration.</p>';
                echo '</section>';
                return;
            }

            try {
                $data = $this->load_gallery_data($gallery_rpc, $contract, $token_id);
            } catch (Throwable $err) {
                echo '<p class="gallerynft-error">' . esc_html($err->getMessage()) . '</p>';
                echo '</section>';
                return;
            }
            ?>
            <div class="gallerynft-editor-heading">
                <div>
                    <span class="gallerynft-muted">On-chain title</span>
                    <h3><?php echo esc_html((string) ($data['gallery']['title'] ?: 'Untitled GalleryNFT')); ?></h3>
                    <?php if (!empty($data['gallery']['description'])) : ?>
                        <p><?php echo esc_html((string) $data['gallery']['description']); ?></p>
                    <?php endif; ?>
                </div>
                <div>
                    <span class="gallerynft-muted">WordPress admin label (local only)</span>
                    <p><strong><?php echo esc_html((string) ($reference['label'] ?: $reference['id'])); ?></strong></p>
                    <p><code><?php echo esc_html($contract); ?></code> token <?php echo esc_html($token_id); ?></p>
                    <p>
                        <button type="button" class="button button-secondary gallerynft-notify-metadata">
                            Ask marketplaces to refresh
                        </button>
                    </p>
                </div>
            </div>
            <details class="gallerynft-add-item-panel" open>
                <summary>Add NFT to this gallery</summary>
                <div class="gallerynft-wallet-forms">
                    <fieldset>
                        <label>
                            <span>Paste OpenSea or objkt URL</span>
                            <div class="gallerynft-inline-control">
                                <input type="url" id="gallerynft-item-url" placeholder="https://opensea.io/item/... or https://objkt.com/tokens/..." />
                                <button type="button" class="button" id="gallerynft-autofill-item">Autofill</button>
                            </div>
                        </label>
                        <input type="hidden" id="gallerynft-item-contract" value="<?php echo esc_attr($contract); ?>" />
                        <input type="hidden" id="gallerynft-item-gallery-id" value="<?php echo esc_attr($token_id); ?>" />
                        <div class="gallerynft-add-item-grid">
                            <label><span>NFT type</span><select id="gallerynft-item-kind"><option value="evm">EVM</option><option value="tezos">Tezos</option></select></label>
                            <label>
                                <span>NFT chain</span>
                                <select id="gallerynft-item-chain-id">
                                    <option value="1">Ethereum (1)</option>
                                    <option value="11155111">Sepolia (11155111)</option>
                                    <option value="8453">Base (8453)</option>
                                    <option value="137">Polygon (137)</option>
                                    <option value="2741">Abstract (2741)</option>
                                </select>
                            </label>
                            <label><span>NFT contract / KT1</span><input type="text" id="gallerynft-item-nft-contract" placeholder="0x... or KT1..." /></label>
                            <label><span>NFT token ID</span><input type="text" id="gallerynft-item-token-id" /></label>
                            <label><span>Display order</span><input type="number" id="gallerynft-item-display-order" value="<?php echo esc_attr((string) (count($data['items']) + 1)); ?>" min="0" /></label>
                            <label><span>Label</span><input type="text" id="gallerynft-item-label" /></label>
                        </div>
                        <label><span>Curator note</span><textarea id="gallerynft-item-note" rows="3"></textarea></label>
                        <button type="button" class="button button-primary" id="gallerynft-add-item">Add item to this gallery</button>
                    </fieldset>
                </div>
            </details>
            <div class="gallerynft-admin-items">
                <?php foreach ($data['items'] as $item) : $metadata = $item['metadata'] ?? []; ?>
                    <article class="gallerynft-admin-item" data-item-key="<?php echo esc_attr((string) $item['itemKey']); ?>">
                        <?php echo $this->render_admin_thumbnail($metadata, $settings); ?>
                        <div class="gallerynft-admin-item-body">
                            <h3><?php echo esc_html((string) ($item['label'] ?: ($metadata['name'] ?? 'Untitled item'))); ?></h3>
                            <?php if (!empty($metadata['artist'])) : ?>
                                <p class="gallerynft-muted">Artist: <?php echo esc_html((string) $metadata['artist']); ?></p>
                            <?php endif; ?>
                            <p class="gallerynft-muted" title="<?php echo esc_attr((string) $item['itemKey']); ?>">
                                Item key: <code><?php echo esc_html($this->shorten((string) $item['itemKey'])); ?></code>
                            </p>
                            <label>
                                <span>Display order</span>
                                <input class="gallerynft-edit-order" type="number" value="<?php echo esc_attr((string) ($item['displayOrder'] ?? 0)); ?>" min="0" />
                            </label>
                            <label>
                                <span>Label</span>
                                <input class="gallerynft-edit-label" type="text" value="<?php echo esc_attr((string) ($item['label'] ?? '')); ?>" />
                            </label>
                            <label>
                                <span>Curator note</span>
                                <textarea class="gallerynft-edit-note" rows="3"><?php echo esc_textarea((string) ($item['note'] ?? '')); ?></textarea>
                            </label>
                            <div class="gallerynft-admin-item-actions">
                                <button type="button" class="button button-primary gallerynft-update-item">Save item fields</button>
                                <button type="button" class="button button-link-delete gallerynft-remove-item">Remove item</button>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if (empty($data['items'])) : ?>
                <p>No active items found in this gallery.</p>
            <?php endif; ?>
        </section>
        <?php
    }

    private function render_admin_thumbnail(array $metadata, array $settings): string
    {
        $image = (string) ($metadata['image'] ?? '');
        if (!$image) {
            return '<div class="gallerynft-admin-thumb gallerynft-media-empty">No image</div>';
        }

        return sprintf(
            '<div class="gallerynft-admin-thumb"><img src="%s" alt="" loading="lazy" /></div>',
            esc_url($this->frontend_media_url($image, $settings))
        );
    }

    private function admin_gallery_summary(array $reference, array $settings): array
    {
        $contract = sanitize_text_field((string) ($reference['contract'] ?? ''));
        $token_id = sanitize_text_field((string) ($reference['token_id'] ?? ''));
        $gallery_rpc = $this->gallery_rpc_url($settings);
        if (!$contract || !$token_id || !$gallery_rpc) {
            return ['title' => '', 'description' => ''];
        }

        $cache_key = 'gallerynft_admin_summary_' . md5($gallery_rpc . '|' . strtolower($contract) . '|' . $token_id);
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return [
                'title' => (string) ($cached['title'] ?? ''),
                'description' => (string) ($cached['description'] ?? ''),
            ];
        }

        try {
            $rpc = new GalleryNFT_RPC($gallery_rpc, $this->evm_rpc_urls($settings), $settings['allow_data_media'] === '1');
            $gallery = $rpc->get_gallery($contract, $token_id);
            $summary = [
                'title' => (string) ($gallery['title'] ?? ''),
                'description' => (string) ($gallery['description'] ?? ''),
            ];
            set_transient($cache_key, $summary, max(60, (int) $settings['cache_ttl']));
            return $summary;
        } catch (Throwable $err) {
            return ['title' => '', 'description' => ''];
        }
    }

    public function shortcode(array $atts): string
    {
        wp_enqueue_style('gallerynft-frontend');

        $atts = shortcode_atts([
            'id' => '',
            'contract' => '',
            'token_id' => '',
            'layout' => '',
            'columns' => '3',
            'cache_ttl' => '',
            'debug' => '0',
        ], $atts, 'gallerynft');

        $settings = $this->settings();
        $reference = null;
        if ($atts['id']) {
            $reference = $this->references()[sanitize_key($atts['id'])] ?? null;
        }

        $contract = sanitize_text_field($atts['contract'] ?: ($reference['contract'] ?? ''));
        $token_id = sanitize_text_field($atts['token_id'] ?: ($reference['token_id'] ?? ''));
        $layout = sanitize_key($atts['layout'] ?: ($reference['layout'] ?? $settings['layout_mode']));

        $gallery_rpc = $this->gallery_rpc_url($settings);
        if (!$contract || !$token_id || !$gallery_rpc) {
            return '<div class="gallerynft-error">GalleryNFT shortcode is missing contract, token ID, or RPC/Alchemy settings.</div>';
        }

        $cache_key = $this->cache_key($gallery_rpc, $contract, $token_id);
        $data = get_transient($cache_key);
        if (!is_array($data)) {
            try {
                $data = $this->load_gallery_data($gallery_rpc, $contract, $token_id);
                $ttl = $atts['cache_ttl'] !== '' ? (int) $atts['cache_ttl'] : (int) $settings['cache_ttl'];
                set_transient($cache_key, $data, max(60, $ttl));
            } catch (Throwable $err) {
                return '<div class="gallerynft-error">' . esc_html($err->getMessage()) . '</div>';
            }
        }

        return $layout === 'plain'
            ? $this->render_plain($data, (int) $atts['columns'], $atts['debug'] === '1')
            : $this->render_bootstrap($data, $atts['debug'] === '1');
    }

    public function ajax_save_reference(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied'], 403);
        }
        check_ajax_referer('gallerynft_ajax', 'nonce');

        $references = $this->references();
        $id = sanitize_key((string) ($_POST['reference_id'] ?? ''));
        if (!$id) {
            $id = 'gallery_' . wp_generate_password(8, false, false);
        }
        $references[$id] = [
            'id' => $id,
            'label' => sanitize_text_field((string) ($_POST['label'] ?? '')),
            'contract' => sanitize_text_field((string) ($_POST['contract'] ?? '')),
            'token_id' => sanitize_text_field((string) ($_POST['token_id'] ?? '')),
            'layout' => sanitize_key((string) ($_POST['layout'] ?? 'bootstrap')),
        ];
        update_option(self::REFERENCES_OPTION, $references);
        wp_send_json_success([
            'id' => $id,
            'shortcode' => sprintf('[gallerynft id="%s"]', $id),
        ]);
    }

    public function ajax_save_default_contract(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied'], 403);
        }
        check_ajax_referer('gallerynft_ajax', 'nonce');

        $contract = sanitize_text_field((string) ($_POST['contract'] ?? ''));
        if (!preg_match('/^0x[a-fA-F0-9]{40}$/', $contract)) {
            wp_send_json_error(['message' => 'Invalid contract address'], 400);
        }

        $settings = $this->settings();
        $settings['default_contract'] = $contract;
        update_option(self::SETTINGS_OPTION, $settings);

        wp_send_json_success([
            'contract' => $contract,
        ]);
    }

    public function ajax_clear_cache(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied'], 403);
        }
        check_ajax_referer('gallerynft_ajax', 'nonce');
        $this->clear_reference_cache();
        wp_send_json_success(['message' => 'Cache cleared']);
    }

    public function ajax_resolve_objkt(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied'], 403);
        }
        check_ajax_referer('gallerynft_ajax', 'nonce');

        $slug = sanitize_title((string) ($_POST['slug'] ?? ''));
        $token_id = preg_replace('/\D+/', '', (string) ($_POST['token_id'] ?? ''));
        if (!$slug || !$token_id) {
            wp_send_json_error(['message' => 'Missing objkt collection slug or token ID'], 400);
        }

        $query = <<<'GRAPHQL'
query ResolveObjktToken($path: String!, $tokenId: String!) {
  token(where: {token_id: {_eq: $tokenId}, fa: {path: {_eq: $path}}}, limit: 1) {
    token_id
    fa_contract
    fa {
      path
      name
    }
  }
}
GRAPHQL;

        $response = wp_remote_post('https://data.objkt.com/v3/graphql', [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode([
                'query' => $query,
                'variables' => [
                    'path' => $slug,
                    'tokenId' => $token_id,
                ],
            ]),
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        $token = is_array($json) ? ($json['data']['token'][0] ?? null) : null;
        $contract = is_array($token) ? (string) ($token['fa_contract'] ?? '') : '';
        if (!preg_match('/^KT1[1-9A-HJ-NP-Za-km-z]{33}$/', $contract)) {
            wp_send_json_error(['message' => 'Could not resolve objkt slug to a KT1 contract'], 404);
        }

        wp_send_json_success([
            'contract' => $contract,
            'token_id' => (string) ($token['token_id'] ?? $token_id),
            'name' => (string) ($token['fa']['name'] ?? ''),
        ]);
    }

    public function register_rest_routes(): void
    {
        register_rest_route('gallerynft/v1', '/media', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_media_proxy'],
            'permission_callback' => '__return_true',
            'args' => [
                'url' => [
                    'required' => true,
                    'type' => 'string',
                ],
            ],
        ]);
    }

    public function rest_media_proxy(WP_REST_Request $request)
    {
        $settings = $this->settings();
        if (($settings['use_media_proxy'] ?? '1') !== '1') {
            return new WP_Error('gallerynft_proxy_disabled', 'Media proxy is disabled.', ['status' => 404]);
        }

        $source = (string) $request->get_param('url');
        $resolved = $this->resolve_proxy_media_url($source);
        if (!$resolved['url']) {
            return new WP_Error('gallerynft_invalid_media_url', 'Unsupported media URL.', ['status' => 400]);
        }

        $tmp = $this->temp_media_file();
        if (!$tmp) {
            return new WP_Error('gallerynft_media_temp_failed', 'Could not create temporary media file.', ['status' => 500]);
        }

        $response = wp_safe_remote_get($resolved['url'], [
            'timeout' => 60,
            'redirection' => 3,
            'stream' => true,
            'filename' => $tmp,
            'limit_response_size' => 100 * 1024 * 1024,
            'headers' => [
                'Accept' => 'image/*,video/*,text/html,application/xhtml+xml,*/*;q=0.8',
            ],
        ]);
        if (is_wp_error($response)) {
            @unlink($tmp);
            return new WP_Error('gallerynft_media_fetch_failed', $response->get_error_message(), ['status' => 502]);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            @unlink($tmp);
            return new WP_Error('gallerynft_media_fetch_failed', 'Media fetch failed.', ['status' => $code ?: 502]);
        }

        $size = is_readable($tmp) ? (int) filesize($tmp) : 0;
        if ($size <= 0) {
            @unlink($tmp);
            return new WP_Error('gallerynft_media_fetch_failed', 'Media response was empty.', ['status' => 502]);
        }
        $expected_size = (int) wp_remote_retrieve_header($response, 'content-length');
        if ($expected_size > 0 && $size < $expected_size) {
            @unlink($tmp);
            return new WP_Error('gallerynft_media_fetch_failed', 'Media response was incomplete.', ['status' => 502]);
        }

        $rest = new WP_REST_Response(['gallerynft_file' => $tmp], 200);
        $content_type = (string) wp_remote_retrieve_header($response, 'content-type');
        if ($content_type) {
            $rest->header('Content-Type', $content_type);
        }
        $rest->header('Content-Length', (string) $size);
        $rest->header('X-Content-Type-Options', 'nosniff');
        $rest->header(
            'Cache-Control',
            $resolved['immutable'] ? 'public, max-age=31536000, immutable' : 'public, max-age=86400, stale-while-revalidate=604800'
        );
        return $rest;
    }

    public function serve_raw_media_response($served, $result, $request, $server)
    {
        if (!$request instanceof WP_REST_Request || $request->get_route() !== '/gallerynft/v1/media') {
            return $served;
        }
        if (!$result instanceof WP_REST_Response) {
            return $served;
        }
        $data = $result->get_data();
        if (!is_array($data) || !array_key_exists('gallerynft_file', $data)) {
            return $served;
        }

        $file = (string) $data['gallerynft_file'];
        if (!is_readable($file)) {
            return $served;
        }

        status_header($result->get_status());
        foreach ($result->get_headers() as $name => $value) {
            header($name . ': ' . $value);
        }
        readfile($file);
        @unlink($file);
        return true;
    }

    private function load_gallery_data(string $rpc_url, string $contract, string $token_id): array
    {
        $settings = $this->settings();
        $rpc = new GalleryNFT_RPC($rpc_url, $this->evm_rpc_urls($settings), $settings['allow_data_media'] === '1');
        $gallery = $rpc->get_gallery($contract, $token_id);
        $token_uri = $rpc->token_uri($contract, $token_id);
        $items = [];

        foreach ($rpc->get_gallery_items($contract, $token_id) as $item_key) {
            $item = $rpc->get_item($contract, $token_id, $item_key);
            $decoded_ref = $rpc->decode_packed_ref($item['packedRef']);
            $metadata = $rpc->fetch_item_metadata($decoded_ref);
            $items[] = array_merge($item, [
                'itemKey' => $item_key,
                'decodedRef' => $decoded_ref,
                'metadata' => $metadata,
            ]);
        }

        return [
            'gallery' => $gallery,
            'tokenUri' => $token_uri,
            'items' => $items,
        ];
    }

    private function render_bootstrap(array $data, bool $debug = false): string
    {
        ob_start();
        ?>
        <section class="gallerynft gallerynft-bootstrap">
            <header class="mb-4">
                <h2><?php echo esc_html($data['gallery']['title'] ?: 'GalleryNFT'); ?></h2>
                <?php if (!empty($data['gallery']['description'])) : ?>
                    <p class="lead"><?php echo esc_html($data['gallery']['description']); ?></p>
                <?php endif; ?>
            </header>
            <div class="row g-4">
                <?php foreach ($data['items'] as $item) : $metadata = $item['metadata'] ?? []; ?>
                    <div class="col-12 col-sm-6 col-lg-4">
                        <?php if ($debug) : ?><!-- GalleryNFT item <?php echo esc_html(wp_json_encode(['decodedRef' => $item['decodedRef'] ?? null, 'metadataKeys' => array_keys($metadata)])); ?> --><?php endif; ?>
                        <article class="card h-100 gallerynft-card">
                            <?php echo $this->render_media($metadata, $this->settings()); ?>
                            <div class="card-body">
                                <h3 class="h5 card-title"><?php echo esc_html($item['label'] ?: ($metadata['name'] ?? 'Untitled item')); ?></h3>
                                <?php if (!empty($metadata['artist'])) : ?>
                                    <p class="small text-muted mb-2"><?php echo esc_html($metadata['artist']); ?></p>
                                <?php endif; ?>
                                <?php if (!empty($item['note'])) : ?>
                                    <p class="card-text"><?php echo esc_html($item['note']); ?></p>
                                <?php endif; ?>
                                <?php echo $this->render_marketplace_links($item, $metadata, true); ?>
                            </div>
                        </article>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    private function render_plain(array $data, int $columns, bool $debug = false): string
    {
        $columns = max(1, min(6, $columns));
        ob_start();
        ?>
        <section class="gallerynft gallerynft-plain" style="--gallerynft-columns: <?php echo esc_attr((string) $columns); ?>">
            <header class="gallerynft-header">
                <h2><?php echo esc_html($data['gallery']['title'] ?: 'GalleryNFT'); ?></h2>
                <?php if (!empty($data['gallery']['description'])) : ?>
                    <p><?php echo esc_html($data['gallery']['description']); ?></p>
                <?php endif; ?>
            </header>
            <div class="gallerynft-grid">
                <?php foreach ($data['items'] as $item) : $metadata = $item['metadata'] ?? []; ?>
                    <?php if ($debug) : ?><!-- GalleryNFT item <?php echo esc_html(wp_json_encode(['decodedRef' => $item['decodedRef'] ?? null, 'metadataKeys' => array_keys($metadata)])); ?> --><?php endif; ?>
                    <article class="gallerynft-card">
                        <?php echo $this->render_media($metadata, $this->settings()); ?>
                        <h3><?php echo esc_html($item['label'] ?: ($metadata['name'] ?? 'Untitled item')); ?></h3>
                        <?php if (!empty($metadata['artist'])) : ?><p class="gallerynft-muted"><?php echo esc_html($metadata['artist']); ?></p><?php endif; ?>
                        <?php if (!empty($item['note'])) : ?><p><?php echo esc_html($item['note']); ?></p><?php endif; ?>
                        <?php echo $this->render_marketplace_links($item, $metadata, false); ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    private function render_media(array $metadata, array $settings): string
    {
        $animation = (string) ($metadata['animation'] ?? '');
        $image = (string) ($metadata['image'] ?? '');
        // Card previews should stay visually stable. Prefer the thumbnail/display image
        // when available; use animation/artifact only as a fallback.
        $src = $image ?: $animation;
        if (!$src) {
            return '<div class="gallerynft-media gallerynft-media-empty">No preview</div>';
        }

        $safe = esc_url($this->frontend_media_url($src, $settings));
        $is_animation = $image === '' && $animation !== '';
        $mime = $is_animation
            ? strtolower((string) ($metadata['mime'] ?? $metadata['animationMime'] ?? ''))
            : strtolower((string) ($metadata['imageMime'] ?? ''));
        $type = $this->media_type($src, $mime, $is_animation);

        if ($type === 'video') {
            return '<video class="gallerynft-media card-img-top" src="' . $safe . '" controls muted playsinline preload="metadata"></video>';
        }
        if ($type === 'iframe') {
            if (($settings['allow_interactive_media'] ?? '1') !== '1') {
                return '<div class="gallerynft-media gallerynft-media-empty">Interactive preview disabled</div>';
            }
            return '<iframe class="gallerynft-media card-img-top" src="' . $safe . '" sandbox="allow-scripts allow-same-origin" loading="lazy" scrolling="no"></iframe>';
        }
        $out = '<img class="gallerynft-media card-img-top" src="' . $safe . '" alt="" loading="lazy" />';
        if ($image && $animation && $animation !== $image) {
            $out .= '<a class="gallerynft-interactive-link" href="' . esc_url($this->frontend_media_url($animation, $settings)) . '" target="_blank" rel="noopener noreferrer">Open interactive media</a>';
        }
        return $out;
    }

    private function render_marketplace_links(array $item, array $metadata, bool $bootstrap): string
    {
        $links = $this->marketplace_links($item['decodedRef'] ?? [], $metadata);
        if (!$links) {
            return '';
        }

        $class = $bootstrap ? 'btn btn-sm btn-outline-secondary me-2 mt-2' : 'gallerynft-market-link';
        $out = '<div class="gallerynft-market-links">';
        foreach ($links as $link) {
            $out .= sprintf(
                '<a class="%s" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_attr($class),
                esc_url($link['url']),
                esc_html($link['label'])
            );
        }
        $out .= '</div>';
        return $out;
    }

    private function marketplace_links(array $decoded_ref, array $metadata = []): array
    {
        if (!empty($metadata['marketplace']) && is_array($metadata['marketplace'])) {
            $url = (string) ($metadata['marketplace']['url'] ?? '');
            $label = (string) ($metadata['marketplace']['label'] ?? 'Marketplace');
            if ($url) {
                return [[
                    'label' => $label,
                    'url' => $url,
                ]];
            }
        }

        $tezos_contract = (string) ($decoded_ref['contract'] ?? '');
        $tezos_token = (string) ($decoded_ref['tokenId'] ?? '');

        if (!$tezos_contract || !$tezos_token) {
            $raw = is_array($metadata['raw'] ?? null) ? $metadata['raw'] : [];
            foreach (['external_url', 'externalUrl', 'displayUri', 'artifactUri'] as $key) {
                $candidate = (string) ($raw[$key] ?? '');
                if (preg_match('~objkt\\.com/tokens/(KT1[1-9A-HJ-NP-Za-km-z]{33})/(\\d+)~', $candidate, $matches)) {
                    $tezos_contract = $matches[1];
                    $tezos_token = $matches[2];
                    break;
                }
            }
        }

        if (($decoded_ref['kind'] ?? '') === 'tezos' && $tezos_contract && $tezos_token) {
            return [[
                'label' => 'objkt',
                'url' => sprintf(
                    'https://objkt.com/tokens/%s/%s',
                    rawurlencode($tezos_contract),
                    rawurlencode($tezos_token)
                ),
            ]];
        }

        if (($decoded_ref['kind'] ?? '') !== 'evm' || empty($decoded_ref['contract']) || empty($decoded_ref['tokenId'])) {
            return [];
        }

        $slug = [
            '1' => 'ethereum',
            '8453' => 'base',
            '137' => 'matic',
        ][(string) ($decoded_ref['chainId'] ?? '')] ?? '';

        if ((string) ($decoded_ref['chainId'] ?? '') === '2741') {
            return [[
                'label' => 'Abstract Scan',
                'url' => sprintf(
                    'https://abscan.org/nft/%s/%s',
                    rawurlencode((string) $decoded_ref['contract']),
                    rawurlencode((string) $decoded_ref['tokenId'])
                ),
            ]];
        }

        if (!$slug) {
            return [];
        }

        return [[
            'label' => 'OpenSea',
            'url' => sprintf(
                'https://opensea.io/item/%s/%s/%s',
                $slug,
                rawurlencode((string) $decoded_ref['contract']),
                rawurlencode((string) $decoded_ref['tokenId'])
            ),
        ]];
    }

    private function media_type(string $url, string $mime, bool $is_animation): string
    {
        $lower = strtolower($url);
        $mime = strtolower($mime);

        if ($this->contains($mime, 'video')) {
            return 'video';
        }
        if ($this->contains($mime, 'html')) {
            return 'iframe';
        }
        if ($this->contains($mime, 'svg')) {
            return $is_animation ? 'iframe' : 'image';
        }
        if ($this->starts_with($lower, 'data:text/html')) {
            return 'iframe';
        }
        if ($this->starts_with($lower, 'data:image/svg')) {
            return $is_animation ? 'iframe' : 'image';
        }
        if (
            $this->ends_with($lower, '.mp4') ||
            $this->ends_with($lower, '.webm') ||
            $this->ends_with($lower, '.mov') ||
            $this->contains($lower, '/mp4') ||
            $this->contains($lower, '/video')
        ) {
            return 'video';
        }
        if (
            $this->ends_with($lower, '.html') ||
            $this->ends_with($lower, '.htm') ||
            ($is_animation && $this->ends_with($lower, '/'))
        ) {
            return 'iframe';
        }
        if ($is_animation && !$this->looks_like_static_image($lower)) {
            return 'iframe';
        }

        return 'image';
    }

    private function looks_like_static_image(string $lower): bool
    {
        return $this->ends_with($lower, '.jpg') ||
            $this->ends_with($lower, '.jpeg') ||
            $this->ends_with($lower, '.png') ||
            $this->ends_with($lower, '.gif') ||
            $this->ends_with($lower, '.webp') ||
            $this->ends_with($lower, '.avif') ||
            $this->ends_with($lower, '.svg') ||
            $this->starts_with($lower, 'data:image/');
    }

    private function settings(): array
    {
        return wp_parse_args(get_option(self::SETTINGS_OPTION, []), [
            'rpc_url' => '',
            'alchemy_api_key' => '',
            'chain_id' => '11155111',
            'factory_address' => '',
            'default_contract' => '',
            'evm_rpc_1' => '',
            'evm_rpc_11155111' => '',
            'evm_rpc_8453' => '',
            'evm_rpc_137' => '',
            'evm_rpc_2741' => '',
            'layout_mode' => 'bootstrap',
            'cache_ttl' => 600,
            'allow_interactive_media' => '1',
            'allow_data_media' => '1',
            'use_media_proxy' => '1',
        ]);
    }

    private function evm_rpc_urls(array $settings): array
    {
        return [
            '1' => (string) ($settings['evm_rpc_1'] ?? '') ?: $this->alchemy_rpc_url($settings, 'eth-mainnet'),
            '11155111' => (string) ($settings['evm_rpc_11155111'] ?? '') ?: $this->alchemy_rpc_url($settings, 'eth-sepolia'),
            '8453' => (string) ($settings['evm_rpc_8453'] ?? '') ?: $this->alchemy_rpc_url($settings, 'base-mainnet'),
            '137' => (string) ($settings['evm_rpc_137'] ?? '') ?: $this->alchemy_rpc_url($settings, 'polygon-mainnet'),
            '2741' => (string) ($settings['evm_rpc_2741'] ?? '') ?: $this->alchemy_rpc_url($settings, 'abstract-mainnet'),
        ];
    }

    private function gallery_rpc_url(array $settings): string
    {
        $explicit = trim((string) ($settings['rpc_url'] ?? ''));
        if ($explicit) {
            return $explicit;
        }
        $chain_id = (string) ($settings['chain_id'] ?? '11155111');
        return $this->evm_rpc_urls($settings)[$chain_id] ?? '';
    }

    private function alchemy_rpc_url(array $settings, string $network): string
    {
        $key = trim((string) ($settings['alchemy_api_key'] ?? ''));
        return $key ? sprintf('https://%s.g.alchemy.com/v2/%s', $network, rawurlencode($key)) : '';
    }

    private function references(): array
    {
        $references = get_option(self::REFERENCES_OPTION, []);
        return is_array($references) ? $references : [];
    }

    private function notice_text(string $notice): string
    {
        return [
            'settings_saved' => 'Settings saved.',
            'reference_saved' => 'Gallery reference saved.',
            'reference_deleted' => 'Gallery reference deleted.',
            'cache_cleared' => 'GalleryNFT shortcode cache cleared.',
            'contract_valid' => 'Contract validation completed successfully.',
            'contract_invalid' => 'Contract validation failed.',
        ][$notice] ?? 'Updated.';
    }

    private function redirect_with_notice(string $notice): void
    {
        wp_safe_redirect(add_query_arg([
            'page' => 'gallerynft',
            'gallerynft_notice' => $notice,
        ], admin_url('admin.php')));
        exit;
    }

    private function cache_key(string $rpc_url, string $contract, string $token_id): string
    {
        return 'gallerynft_render_' . md5($rpc_url . '|' . strtolower($contract) . '|' . $token_id);
    }

    private function clear_reference_cache(): void
    {
        $settings = $this->settings();
        $gallery_rpc = $this->gallery_rpc_url($settings);
        foreach ($this->references() as $reference) {
            if (empty($reference['contract']) || empty($reference['token_id'])) {
                continue;
            }
            delete_transient($this->cache_key($gallery_rpc, (string) $reference['contract'], (string) $reference['token_id']));
        }
    }

    private function shorten(string $value): string
    {
        return strlen($value) > 14 ? substr($value, 0, 8) . '...' . substr($value, -6) : $value;
    }

    private function ends_with(string $value, string $suffix): bool
    {
        if ($suffix === '') {
            return true;
        }
        return substr($value, -strlen($suffix)) === $suffix;
    }

    private function contains(string $value, string $needle): bool
    {
        return $needle === '' || strpos($value, $needle) !== false;
    }

    private function starts_with(string $value, string $prefix): bool
    {
        return substr($value, 0, strlen($prefix)) === $prefix;
    }

    private function frontend_media_url(string $src, array $settings): string
    {
        if (($settings['use_media_proxy'] ?? '1') !== '1' || $this->starts_with($src, 'data:')) {
            return $src;
        }
        return add_query_arg(
            ['url' => rawurlencode($src)],
            rest_url('gallerynft/v1/media')
        );
    }

    private function temp_media_file(): string
    {
        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (function_exists('wp_tempnam')) {
            return (string) wp_tempnam('gallerynft-media');
        }
        $dir = function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir();
        return (string) tempnam($dir, 'gallerynft-media-');
    }

    private function resolve_proxy_media_url(string $source): array
    {
        $source = trim(rawurldecode($source));
        if ($source === '' || $this->starts_with($source, 'data:')) {
            return ['url' => '', 'immutable' => false];
        }
        if ($this->starts_with($source, 'ipfs://')) {
            return [
                'url' => 'https://ipfs.io/ipfs/' . substr($source, 7),
                'immutable' => true,
            ];
        }
        if ($this->starts_with($source, 'ar://')) {
            return [
                'url' => 'https://arweave.net/' . substr($source, 5),
                'immutable' => true,
            ];
        }
        if (!$this->starts_with($source, 'https://')) {
            return ['url' => '', 'immutable' => false];
        }

        $host = strtolower((string) wp_parse_url($source, PHP_URL_HOST));
        if (!$host || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return ['url' => '', 'immutable' => false];
        }
        if (preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host)) {
            return ['url' => '', 'immutable' => false];
        }

        return [
            'url' => $source,
            'immutable' => $host === 'ipfs.io' || $host === 'arweave.net',
        ];
    }

    private function validate_contract(string $rpc_url, string $contract): array
    {
        try {
            $settings = $this->settings();
            $rpc_url = $rpc_url ?: $this->gallery_rpc_url($settings);
            if (!$rpc_url) {
                throw new RuntimeException('RPC URL is not configured.');
            }
            if (!preg_match('/^0x[a-fA-F0-9]{40}$/', $contract)) {
                throw new RuntimeException('Contract address is not a valid EVM address.');
            }

            $rpc = new GalleryNFT_RPC($rpc_url, $this->evm_rpc_urls($settings), $settings['allow_data_media'] === '1');
            $code = $rpc->get_code($contract);
            if (!$code || $code === '0x') {
                throw new RuntimeException('No bytecode found at this address.');
            }
            $metadata = $rpc->contract_name_symbol($contract);

            return [
                'ok' => true,
                'contract' => $contract,
                'message' => 'Contract has bytecode and responds to name()/symbol().',
                'name' => $metadata['name'],
                'symbol' => $metadata['symbol'],
            ];
        } catch (Throwable $err) {
            return [
                'ok' => false,
                'contract' => $contract,
                'message' => $err->getMessage(),
            ];
        }
    }
}
