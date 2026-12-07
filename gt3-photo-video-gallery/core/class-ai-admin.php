<?php

namespace GT3\PhotoVideoGallery;

defined('ABSPATH') OR exit;

class AI_Admin {
	const PAGE       = 'gt3pg-ai';
	const ACTION     = 'gt3pg_ai';
	const ADAPTER    = 'mcp-adapter/mcp-adapter.php';
	const KEY_PREFIX = 'GT3 Gallery AI';
	const CAPABILITY = 'manage_options';

	private static $instance = null;

	/** @return self */
	public static function instance(){
		if(is_null(static::$instance)) {
			static::$instance = new static();
		}

		return static::$instance;
	}

	private function __construct(){
		add_action('admin_menu', array( $this, 'admin_menu' ), 20);
		add_action('admin_post_'.self::ACTION, array( $this, 'handle' ));
	}

	public function admin_menu(){
		if(Abilities::pro_active()) {
			return;
		}
		$hook = add_submenu_page(
			'gt3_photo_gallery_options',
			__('AI Assistant', 'gt3pg'),
			__('AI Assistant', 'gt3pg'),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render' )
		);
		if($hook) {
			add_action('admin_print_scripts-'.$hook, array( $this, 'remove_notices' ));
			add_action('admin_head-'.$hook, array( $this, 'print_styles' ));
		}
	}

	public function remove_notices(){
		remove_all_actions('admin_notices');
		remove_all_actions('all_admin_notices');
		remove_all_actions('user_admin_notices');
		remove_all_actions('network_admin_notices');
	}

	private function page_url($args = array()){
		return add_query_arg(array_merge(array( 'page' => self::PAGE ), $args), admin_url('admin.php'));
	}

	private function action_url($do, $args = array()){
		return wp_nonce_url(add_query_arg(array_merge(array( 'action' => self::ACTION, 'do' => $do ), $args), admin_url('admin-post.php')), self::ACTION);
	}

	private function install_adapter(){
		if(!current_user_can('activate_plugins')) {
			return new \WP_Error('denied', __('Your account cannot activate plugins.', 'gt3pg'));
		}
		require_once ABSPATH.'wp-admin/includes/plugin.php';
		if(!file_exists(WP_PLUGIN_DIR.'/'.self::ADAPTER)) {
			if(!current_user_can('install_plugins')) {
				return new \WP_Error('denied', __('Your account cannot install plugins.', 'gt3pg'));
			}
			require_once ABSPATH.'wp-admin/includes/file.php';
			require_once ABSPATH.'wp-admin/includes/plugin-install.php';
			require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
			$api = plugins_api('plugin_information', array(
				'slug'   => dirname(self::ADAPTER),
				'fields' => array( 'sections' => false ),
			));
			if(is_wp_error($api)) {
				return $api;
			}
			$skin     = new \WP_Ajax_Upgrader_Skin();
			$upgrader = new \Plugin_Upgrader($skin);
			$result   = $upgrader->install($api->download_link);
			if(is_wp_error($result)) {
				return $result;
			}
			if(is_wp_error($skin->result)) {
				return $skin->result;
			}
			if($skin->get_errors()->has_errors()) {
				return new \WP_Error('install', $skin->get_error_messages());
			}
			if(!$result) {
				return new \WP_Error('filesystem', __('WordPress cannot write to the plugins folder on this server.', 'gt3pg'));
			}
			wp_clean_plugins_cache();
		}
		$activated = activate_plugin(self::ADAPTER);

		return is_wp_error($activated) ? $activated : true;
	}

	private function key_transient(){
		return 'gt3pg_ai_key_'.get_current_user_id();
	}

	public function handle(){
		if(Abilities::pro_active()) {
			return;
		}
		if(!current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You are not allowed to do this.', 'gt3pg'), 403);
		}
		check_admin_referer(self::ACTION);

		$do     = isset($_REQUEST['do']) ? sanitize_key(wp_unslash($_REQUEST['do'])) : '';
		$notice = '';

		switch($do) {
			case 'enable':
			case 'disable':
				update_option(Abilities::OPTION, 'enable' === $do ? '1' : '0');
				$notice = 'enable' === $do ? 'enabled' : 'disabled';
				break;

			case 'create_key':
				if(!wp_is_application_passwords_available_for_user(wp_get_current_user())) {
					$notice = 'no_app_passwords';
					break;
				}
				$created = \WP_Application_Passwords::create_new_application_password(
					get_current_user_id(),
					array( 'name' => sprintf('%s (%s)', self::KEY_PREFIX, wp_date('Y-m-d H:i')) )
				);
				if(is_wp_error($created)) {
					$notice = 'key_failed';
					break;
				}
				set_transient($this->key_transient(), $created[0], 10 * MINUTE_IN_SECONDS);
				$notice = 'key_created';
				break;

			case 'install_adapter':
				$result = $this->install_adapter();
				if(is_wp_error($result)) {
					set_transient('gt3pg_ai_error_'.get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS);
					$notice = 'adapter_failed';
				} else {
					$notice = 'adapter_ready';
				}
				break;

			case 'revoke_key':
				$uuid = isset($_REQUEST['uuid']) ? sanitize_text_field(wp_unslash($_REQUEST['uuid'])) : '';
				$key  = \WP_Application_Passwords::get_user_application_password(get_current_user_id(), $uuid);
				if($key && 0 === strpos($key['name'], self::KEY_PREFIX)) {
					\WP_Application_Passwords::delete_application_password(get_current_user_id(), $uuid);
					$notice = 'key_revoked';
				}
				break;

			case 'revoke_app':
				$owner = isset($_REQUEST['user']) ? absint($_REQUEST['user']) : 0;
				$grant = isset($_REQUEST['grant']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash($_REQUEST['grant'])) : '';
				$notice = $owner && $grant && OAuth::revoke_grant($owner, $grant) ? 'app_revoked' : 'app_not_found';
				break;
		}

		$sections = array( 'create_key' => 's2', 'revoke_key' => 's2', 'revoke_app' => 's2' );
		wp_safe_redirect($this->page_url($notice ? array( 'notice' => $notice ) : array()).'#'.(isset($sections[$do]) ? $sections[$do] : 's1'));
		exit;
	}

	private function requirements(){
		$adapter_file = WP_PLUGIN_DIR.'/'.self::ADAPTER;
		$adapter_can  = current_user_can('activate_plugins') && (file_exists($adapter_file) || current_user_can('install_plugins'));

		return apply_filters('gt3pg/ai/requirements', array(
			'abilities' => array(
				'ok'      => function_exists('wp_register_ability'),
				'name'    => __('WordPress', 'gt3pg'),
				'version' => get_bloginfo('version'),
				'state'   => array( __('Version is compatible', 'gt3pg'), __('Needs an update', 'gt3pg') ),
				'label' => sprintf(__('WordPress %s', 'gt3pg'), get_bloginfo('version')),
				'desc'  => __('Lets plugins offer tools to AI apps.', 'gt3pg'),
				'need'  => __('Needs WordPress 6.9 or newer.', 'gt3pg'),
				'fix'   => array( __('Update WordPress', 'gt3pg'), admin_url('update-core.php') ),
			),
			'adapter'   => array(
				'ok'      => class_exists('WP\\MCP\\Core\\McpAdapter'),
				'name'    => __('MCP Adapter', 'gt3pg'),
				'version' => defined('WP_MCP_VERSION') ? WP_MCP_VERSION : '',
				'state'   => array( __('Installed and active', 'gt3pg'), file_exists($adapter_file) ? __('Not active', 'gt3pg') : __('Not installed', 'gt3pg') ),
				'label' => defined('WP_MCP_VERSION') ? sprintf(__('MCP Adapter %s', 'gt3pg'), WP_MCP_VERSION) : __('MCP Adapter', 'gt3pg'),
				'desc'  => $this->adapter_host() ? sprintf(__('Included in %s. Connects AI apps to WordPress.', 'gt3pg'), $this->adapter_host()) : __('Free official plugin from WordPress.org. Connects AI apps to WordPress.', 'gt3pg'),
				'need'  => file_exists($adapter_file)
					? __('Installed but not active. This free official plugin from WordPress.org connects AI apps to WordPress.', 'gt3pg')
					: __('Not installed. This free official plugin from WordPress.org connects AI apps to WordPress.', 'gt3pg').($adapter_can ? '' : ' '.__('Ask the site administrator to install it.', 'gt3pg')),
				'fix'   => $adapter_can ? array( file_exists($adapter_file) ? __('Activate MCP Adapter', 'gt3pg') : __('Install and activate', 'gt3pg'), $this->action_url('install_adapter'), file_exists($adapter_file) ? __('Activating…', 'gt3pg') : __('Installing…', 'gt3pg') ) : null,
			),
		));
	}

	private function adapter_host(){
		if(!class_exists('WP\\MCP\\Core\\McpAdapter')) {
			return '';
		}
		$file = wp_normalize_path((new \ReflectionClass('WP\\MCP\\Core\\McpAdapter'))->getFileName());
		$root = trailingslashit(wp_normalize_path(WP_PLUGIN_DIR));
		if(0 !== strpos($file, $root)) {
			return '';
		}
		$slug = strtok(substr($file, strlen($root)), '/');
		if('mcp-adapter' === $slug) {
			return '';
		}
		if(!function_exists('get_plugins')) {
			require_once ABSPATH.'wp-admin/includes/plugin.php';
		}
		foreach(get_plugins('/'.$slug) as $plugin) {
			return $plugin['Name'];
		}

		return $slug;
	}

	private function notices(){
		return array(
			'enabled'          => array( 'success', __('Access is on.', 'gt3pg') ),
			'disabled'         => array( 'success', __('Access is off. Connected apps can no longer reach your galleries.', 'gt3pg') ),
			'key_created'      => array( 'success', __('Key created. Copy the settings for your app now: the key is shown only once.', 'gt3pg') ),
			'key_failed'       => array( 'error', __('The key could not be created. Check that Application Passwords are allowed on this site.', 'gt3pg') ),
			'adapter_ready'    => array( 'success', __('MCP Adapter is installed and active.', 'gt3pg') ),
			'adapter_failed'   => array( 'error', __('MCP Adapter could not be installed here. Install it from Plugins, Add New Plugin, by searching for MCP Adapter.', 'gt3pg') ),
			'key_revoked'      => array( 'success', __('Key revoked. Apps using it are disconnected.', 'gt3pg') ),
			'no_app_passwords' => array( 'error', __('Application Passwords are off on this site, so a key cannot be created.', 'gt3pg') ),
			'app_revoked'      => array( 'success', __('App disconnected. It has to sign in again to reach your galleries.', 'gt3pg') ),
			'app_not_found'    => array( 'error', __('That app is no longer connected.', 'gt3pg') ),
		);
	}

	private function keys($user_id){
		return array_values(array_filter(
			\WP_Application_Passwords::get_user_application_passwords($user_id),
			function($key){
				return 0 === strpos($key['name'], self::KEY_PREFIX);
			}
		));
	}

	private function server_name(){
		$host = wp_parse_url(home_url(), PHP_URL_HOST);

		return 'gt3-gallery-'.sanitize_title(str_replace('.', '-', (string) $host));
	}

	private function connections(){
		$users = get_users(array(
			'meta_key' => OAuth::GRANTS_META,
			'fields'   => array( 'ID', 'display_name' ),
			'number'   => 200,
		));
		$list  = array();
		foreach($users as $owner) {
			foreach(OAuth::grants($owner->ID) as $grant_id => $grant) {
				$list[] = array_merge($grant, array(
					'id'      => $grant_id,
					'user_id' => (int) $owner->ID,
					'user'    => $owner->display_name,
				));
			}
		}
		usort($list, function($a, $b){
			return max($b['last_used'], $b['created']) - max($a['last_used'], $a['created']);
		});

		return $list;
	}

	private function form($do, $label, $class, $fields = array(), $attrs = ''){
		static $nonce = null;
		if(null === $nonce) {
			$nonce = wp_create_nonce(self::ACTION);
		}
		$html = '<form class="gt3ai-form" method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
			.'<input type="hidden" name="action" value="'.esc_attr(self::ACTION).'">'
			.'<input type="hidden" name="do" value="'.esc_attr($do).'">'
			.'<input type="hidden" name="_wpnonce" value="'.esc_attr($nonce).'">';
		foreach($fields as $name => $value) {
			$html .= '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
		}

		return $html.'<button type="submit" class="'.esc_attr($class).'"'.$attrs.'>'.$label.'</button></form>';
	}

	private function icon($name, $size = 18){
		$paths = array(
			'check'  => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
			'alert'  => '<path d="M12 6v7M12 17.5v.5"/>',
			'cross'  => '<path d="M6 6l12 12M18 6L6 18"/>',
			'down'   => '<path d="M12 5v14M6 13l6 6 6-6"/>',
			'reload' => '<path d="M20 12a8 8 0 1 1-2.3-5.6"/><path d="M20 4v5h-5"/>',
			'key'    => '<circle cx="8" cy="15" r="4"/><path d="M11 12l8-8M16 7l3 3"/>',
		);

		return '<svg aria-hidden="true" focusable="false" width="'.(int) $size.'" height="'.(int) $size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">'.(isset($paths[$name]) ? $paths[$name] : '').'</svg>';
	}

	private function notice_for($section){
		$notice = isset($_GET['notice']) ? sanitize_key(wp_unslash($_GET['notice'])) : '';
		$map    = array(
			's1' => array( 'enabled', 'disabled', 'adapter_ready', 'adapter_failed' ),
			's2' => array( 'key_created', 'key_failed', 'key_revoked', 'no_app_passwords', 'app_revoked', 'app_not_found' ),
		);
		$notices = $this->notices();
		if(!isset($notices[$notice]) || !in_array($notice, $map[$section], true)) {
			return '';
		}
		$text  = $notices[$notice][1];
		$error = 'adapter_failed' === $notice ? get_transient('gt3pg_ai_error_'.get_current_user_id()) : '';
		if($error) {
			$text .= ' '.$error;
		}

		return '<p class="gt3ai-toast is-'.esc_attr($notices[$notice][0]).'" role="status">'.esc_html($text).'</p>';
	}

	private function section_head($number, $title, $lead, $aside = ''){
		?>
		<div class="gt3ai-shead">
			<div class="gt3ai-shead__title">
				<span class="gt3ai-shead__num" aria-hidden="true"><?php echo esc_html($number); ?></span>
				<div>
					<h2 id="gt3ai-s<?php echo (int) $number; ?>-title"><?php echo esc_html($title); ?></h2>
					<p><?php echo esc_html($lead); ?></p>
				</div>
			</div>
			<?php echo $aside; ?>
		</div>
		<?php
	}

	public function render(){
		if(!current_user_can(self::CAPABILITY)) {
			return;
		}
		$requirements = $this->requirements();
		$ready        = true;
		foreach($requirements as $requirement) {
			$ready = $ready && $requirement['ok'];
		}
		$enabled   = Abilities::is_enabled();
		$active    = $ready && $enabled;
		$user      = wp_get_current_user();
		$fresh_key = get_transient($this->key_transient());
		if($fresh_key) {
			delete_transient($this->key_transient());
		}
		$notice  = isset($_GET['notice']) ? sanitize_key(wp_unslash($_GET['notice'])) : '';
		$keys    = $this->keys($user->ID);
		$apps    = $this->connections();
		$https   = 'https' === wp_parse_url(home_url(), PHP_URL_SCHEME);
		$linked  = count($apps) + count($keys);

		if(!$ready) {
			$status_1 = __('Something is missing', 'gt3pg');
		} else {
			$status_1 = $enabled ? __('Ready, access on', 'gt3pg') : __('Ready, access off', 'gt3pg');
		}
		if(!$active) {
			$status_2 = __('Turn on access first', 'gt3pg');
		} else {
			$status_2 = $linked ? sprintf(_n('%d app connected', '%d apps connected', $linked, 'gt3pg'), $linked) : __('No app connected', 'gt3pg');
		}
		?>
		<div class="wrap gt3ai">
			<svg class="gt3ai-sprite" aria-hidden="true" focusable="false"><defs>
				<g id="gt3ai-a1"><rect width="100" height="80" fill="#f2f2ef"/><circle cx="68" cy="28" r="15" fill="#ff6b4a"/><path d="M0 80V58q28-24 56-4t44-6v32z" fill="#0e0f0c"/><path d="M0 80V70q40-14 100-2v12z" fill="#c6f432"/></g>
				<g id="gt3ai-a2"><rect width="100" height="80" fill="#ff6b4a"/><path d="M0 80L50 14l50 66z" fill="#f2f2ef"/><path d="M26 80l24-32 24 32z" fill="#0e0f0c"/></g>
				<g id="gt3ai-a3"><rect width="100" height="80" fill="#7c5cff"/><path d="M28 80V40a22 22 0 0 1 44 0v40z" fill="#f2f2ef"/><path d="M40 80V44a10 10 0 0 1 20 0v36z" fill="#0e0f0c"/></g>
				<g id="gt3ai-a4"><rect width="100" height="80" fill="#2a2b26"/><path d="M0 80a70 70 0 0 1 70-70v70z" fill="#c6f432"/><circle cx="80" cy="24" r="9" fill="#f2f2ef"/></g>
				<g id="gt3ai-a5"><rect width="100" height="80" fill="#c6f432"/><circle cx="50" cy="40" r="26" fill="#0e0f0c"/><circle cx="50" cy="40" r="12" fill="#c6f432"/><rect y="38" width="100" height="4" fill="#0e0f0c"/></g>
				<g id="gt3ai-a6"><rect width="100" height="80" fill="#9cc9ff"/><rect x="14" y="14" width="30" height="66" fill="#0e0f0c"/><rect x="50" y="34" width="22" height="46" fill="#f2f2ef"/><rect x="78" y="24" width="14" height="56" fill="#7c5cff"/></g>
			</defs></svg>

			<header class="gt3ai-hero">
				<div class="gt3ai-hero__top">
					<div class="gt3ai-hero__text">
						<span class="gt3ai-pill"><span class="gt3ai-pill__dot<?php echo $active ? ' is-on' : ''; ?>" aria-hidden="true"></span><?php echo $active ? esc_html__('AI access is on', 'gt3pg') : esc_html__('AI access is off', 'gt3pg'); ?></span>
						<h1 class="gt3ai-hero__title"><?php esc_html_e('Let your AI app see your galleries', 'gt3pg'); ?></h1>
						<p class="gt3ai-hero__lead"><?php esc_html_e('Your AI app can look at the photos in your galleries and read their titles, alt text and captions, for example to suggest better alt text or pick the strongest shots. It runs on your own AI subscription and only reads: nothing on the site is changed.', 'gt3pg'); ?></p>
					</div>
					<div class="gt3ai-mosaic<?php echo $active ? '' : ' is-off'; ?>" aria-hidden="true">
						<?php
						$tiles = array( array( 'a', 1, 2 ), array( 'c', 3, 4 ), array( 'b', 5, 6 ), array( 'b', 6, 5 ), array( 'a', 2, 1 ), array( 'c', 4, 3 ) );
						foreach($tiles as $tile) {
							printf(
								'<div class="gt3ai-tile is-%1$s"><svg viewBox="0 0 100 80" preserveAspectRatio="xMidYMid slice"><use href="#gt3ai-a%2$d"/></svg><svg class="gt3ai-tile__back" viewBox="0 0 100 80" preserveAspectRatio="xMidYMid slice"><use href="#gt3ai-a%3$d"/></svg></div>',
								$tile[0],
								$tile[1],
								$tile[2]
							);
						}
						?>
					</div>
				</div>
				<nav class="gt3ai-nav" aria-label="<?php esc_attr_e('Steps', 'gt3pg'); ?>">
					<?php
					$nav = array(
						array( '01', 's1', __('Turn on access', 'gt3pg'), $status_1 ),
						array( '02', 's2', __('Connect your AI app', 'gt3pg'), $status_2 ),
					);
					foreach($nav as $item) :
						?>
						<a class="gt3ai-nav__item" href="#<?php echo esc_attr($item[1]); ?>">
							<span class="gt3ai-nav__num" aria-hidden="true"><?php echo esc_html($item[0]); ?></span>
							<span class="gt3ai-nav__text"><span class="gt3ai-nav__label"><?php echo esc_html($item[2]); ?></span><span class="gt3ai-nav__status"><?php echo esc_html($item[3]); ?></span></span>
							<?php echo $this->icon('down'); ?>
						</a>
					<?php endforeach; ?>
				</nav>
			</header>

			<?php
			$this->render_access($requirements, $ready, $enabled, $https);
			$this->render_connect($user, $fresh_key, $keys, $apps, $ready, $enabled, $https, 0 === strpos($notice, 'key') || 'no_app_passwords' === $notice);
			?>
			<section class="gt3ai-pro" aria-labelledby="gt3ai-pro-title">
				<div class="gt3ai-pro__text">
					<h2 id="gt3ai-pro-title"><?php esc_html_e('Let your app make the changes too', 'gt3pg'); ?></h2>
					<p><?php esc_html_e('With GT3 Photo & Video Gallery Pro, the same connection can also edit. Your app writes alt text and captions straight into the media library, builds new galleries, adds, removes and reorders photos, and changes the layout. Every change is listed here and can be undone with one click.', 'gt3pg'); ?></p>
				</div>
				<a class="gt3ai-btn is-lime" href="https://gt3themes.com/gt3-photo-and-video-gallery-pro/" target="_blank" rel="noopener"><?php esc_html_e('See GT3 Photo & Video Gallery Pro', 'gt3pg'); ?></a>
			</section>
		</div>
		<?php
		$this->render_script();
	}

	private function render_access($requirements, $ready, $enabled, $https){
		$cards = array();
		foreach($requirements as $requirement) {
			$cards[] = array_merge(array( 'kind' => 'required' ), $requirement);
		}
		if(!OAuth::supported()) {
			$cards[] = array(
				'kind'  => 'signin',
				'ok'    => false,
				'name'  => __('Readable site addresses', 'gt3pg'),
				'state' => array( '', __('Plain links', 'gt3pg') ),
				'need'  => __('Signing in from your AI app needs readable site addresses. Choose any option except Plain in Settings, Permalinks, or connect with a key.', 'gt3pg'),
				'fix'   => array( __('Open Permalinks', 'gt3pg'), admin_url('options-permalink.php') ),
				'note'  => __('Keys still work.', 'gt3pg'),
			);
		}
		if(!$https) {
			$cards[] = array(
				'kind'  => 'cloud',
				'ok'    => false,
				'name'  => __('Public https address', 'gt3pg'),
				'state' => array( '', __('Not set up', 'gt3pg') ),
				'need'  => __('This site is served over http. Claude, ChatGPT and other cloud apps cannot reach it yet. Apps on this computer, such as Claude Code or Cursor, can still connect.', 'gt3pg'),
				'fix'   => null,
				'note'  => __('Local apps still work.', 'gt3pg'),
			);
		}
		$required = array_filter($cards, function($card){
			return 'required' === $card['kind'];
		});
		$done     = count(array_filter($required, function($card){
			return $card['ok'];
		}));
		$lead     = sprintf(__('%1$d of %2$d required items are ready.', 'gt3pg'), $done, count($required));
		if(!$https) {
			$lead .= ' '.__('Cloud apps need 1 more.', 'gt3pg');
		}
		$tags = array(
			'required' => __('Required', 'gt3pg'),
			'signin'   => __('For sign-in', 'gt3pg'),
			'cloud'    => __('Cloud apps only', 'gt3pg'),
		);
		?>
		<section id="s1" class="gt3ai-section" aria-labelledby="gt3ai-s1-title">
			<?php
			$this->section_head('01', __('Turn on access', 'gt3pg'), $lead, '<a class="gt3ai-btn is-ghost gt3ai-recheck" href="'.esc_url($this->page_url().'#s1').'">'.$this->icon('reload', 16).'<span>'.esc_html__('Check again', 'gt3pg').'</span></a>');
			echo $this->notice_for('s1');
			?>
			<div class="gt3ai-cards">
				<?php foreach($cards as $card) : ?>
					<?php
					$state = 'is-ok';
					if(!$card['ok']) {
						$state = 'required' === $card['kind'] ? 'is-missing' : 'is-warn';
					}
					$name = isset($card['name']) ? $card['name'] : $card['label'];
					?>
					<article class="gt3ai-card <?php echo esc_attr($state); ?>">
						<div class="gt3ai-card__top">
							<span class="gt3ai-badge"><?php echo $this->icon($card['ok'] ? 'check' : ('is-missing' === $state ? 'cross' : 'alert')); ?><?php echo esc_html(isset($card['state']) ? $card['state'][$card['ok'] ? 0 : 1] : ($card['ok'] ? __('Ready', 'gt3pg') : __('Missing', 'gt3pg'))); ?></span>
							<span class="gt3ai-tag<?php echo 'required' === $card['kind'] ? '' : ' is-dashed'; ?>"><?php echo esc_html($tags[$card['kind']]); ?></span>
						</div>
						<div class="gt3ai-card__body">
							<h3><?php echo esc_html($name); ?><?php if(!empty($card['version'])) : ?> <span class="gt3ai-mono"><?php echo esc_html($card['version']); ?></span><?php endif; ?></h3>
							<p><?php echo esc_html($card['ok'] ? $card['desc'] : $card['need']); ?></p>
						</div>
						<?php if(!$card['ok'] && !empty($card['fix'])) : ?>
							<a class="gt3ai-btn is-ink gt3ai-fix" href="<?php echo esc_url($card['fix'][1]); ?>"<?php echo isset($card['fix'][2]) ? ' data-busy="'.esc_attr($card['fix'][2]).'"' : ''; ?>><?php echo esc_html($card['fix'][0]); ?></a>
						<?php elseif(!empty($card['note'])) : ?>
							<strong class="gt3ai-card__note"><?php echo esc_html($card['note']); ?></strong>
						<?php endif; ?>
					</article>
				<?php endforeach; ?>
			</div>

			<div class="gt3ai-strip<?php echo $ready && $enabled ? ' is-on' : ''; ?>">
				<div class="gt3ai-strip__text">
					<strong><?php echo $ready && $enabled ? esc_html__('AI access is on', 'gt3pg') : esc_html__('AI access is off', 'gt3pg'); ?></strong>
					<span>
						<?php
						if(!$ready) {
							esc_html_e('Finish the required items above, then turn it on.', 'gt3pg');
						} elseif($enabled) {
							esc_html_e('Connected apps can see your galleries.', 'gt3pg');
						} else {
							esc_html_e('No app can see your galleries. Turn it on when you are ready.', 'gt3pg');
						}
						?>
					</span>
				</div>
				<span class="gt3ai-strip__word" aria-hidden="true"><?php echo $ready && $enabled ? esc_html__('On', 'gt3pg') : esc_html__('Off', 'gt3pg'); ?></span>
				<?php
				if($ready) {
					echo $this->form(
						$enabled ? 'disable' : 'enable',
						'<span class="gt3ai-switch__knob" aria-hidden="true"></span>',
						'gt3ai-switch',
						array(),
						' role="switch" aria-checked="'.($enabled ? 'true' : 'false').'" aria-label="'.esc_attr__('AI access', 'gt3pg').'"'
					);
				} else {
					echo '<button type="button" class="gt3ai-switch" role="switch" aria-checked="false" aria-disabled="true" aria-label="'.esc_attr__('AI access', 'gt3pg').'" disabled><span class="gt3ai-switch__knob" aria-hidden="true"></span></button>';
				}
				?>
			</div>
		</section>
		<?php
	}

	private function render_connect($user, $fresh_key, $keys, $apps, $ready, $enabled, $https, $open_keys){
		?>
		<section id="s2" class="gt3ai-section" aria-labelledby="gt3ai-s2-title">
			<?php
			$this->section_head('02', __('Connect your AI app', 'gt3pg'), __('Your app sends you here to sign in. It then works with your account\'s rights, so on a client site sign in as an Editor rather than an Administrator.', 'gt3pg'));
			echo $this->notice_for('s2');

			if(!$ready) {
				echo '<p class="gt3ai-note">'.esc_html__('Available once everything required in step 1 is in place.', 'gt3pg').'</p></section>';

				return;
			}
			?>
			<div class="gt3ai-apps">
				<div class="gt3ai-apps__head">
					<h3><?php esc_html_e('Connected apps', 'gt3pg'); ?></h3>
					<span class="gt3ai-count"><?php echo (int) count($apps); ?></span>
				</div>
				<?php if($apps) : ?>
					<ul class="gt3ai-applist">
						<?php foreach($apps as $index => $app) : ?>
							<?php
							$line = array(
								in_array(OAuth::SCOPE_WRITE, (array) $app['scope'], true) ? __('Can see and edit', 'gt3pg') : __('Can only see', 'gt3pg'),
								OAuth::is_loopback($app['host']) ? __('on this computer', 'gt3pg') : $app['host'],
							);
							if($app['user_id'] !== (int) $user->ID) {
								$line[] = sprintf(__('signed in as %s', 'gt3pg'), $app['user']);
							}
							$confirm = 'gt3ai-confirm-'.$index;
							?>
							<li class="gt3ai-app">
								<div class="gt3ai-app__row">
									<span class="gt3ai-app__avatar" aria-hidden="true"><?php echo esc_html(mb_strtoupper(mb_substr($app['client_name'], 0, 1))); ?></span>
									<div class="gt3ai-app__text">
										<strong><?php echo esc_html($app['client_name']); ?></strong>
										<span class="gt3ai-app__line"><span class="gt3ai-dot<?php echo $enabled ? ' is-on' : ''; ?>" aria-hidden="true"></span><?php echo $enabled ? esc_html(implode(', ', $line)) : esc_html__('Paused while access is off', 'gt3pg'); ?></span>
									</div>
									<span class="gt3ai-app__used"><?php echo $app['last_used'] ? esc_html(sprintf(__('Last used %s ago', 'gt3pg'), human_time_diff($app['last_used']))) : esc_html__('Not used yet', 'gt3pg'); ?></span>
									<button type="button" class="gt3ai-btn is-danger gt3ai-ask" aria-expanded="false" aria-controls="<?php echo esc_attr($confirm); ?>"><?php esc_html_e('Disconnect', 'gt3pg'); ?></button>
								</div>
								<div class="gt3ai-confirm" id="<?php echo esc_attr($confirm); ?>" role="group" aria-label="<?php echo esc_attr(sprintf(__('Disconnect %s', 'gt3pg'), $app['client_name'])); ?>" hidden>
									<span><strong><?php echo esc_html(sprintf(__('Disconnect %s?', 'gt3pg'), $app['client_name'])); ?></strong> <?php esc_html_e('It loses access now and has to sign in again.', 'gt3pg'); ?></span>
									<div class="gt3ai-confirm__actions">
										<?php echo $this->form('revoke_app', esc_html__('Disconnect', 'gt3pg'), 'gt3ai-btn is-red', array( 'user' => $app['user_id'], 'grant' => $app['id'] )); ?>
										<button type="button" class="gt3ai-btn is-soft gt3ai-keep"><?php esc_html_e('Keep connected', 'gt3pg'); ?></button>
									</div>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="gt3ai-empty"><?php esc_html_e('No app is connected yet. Pick your app below and follow the steps.', 'gt3pg'); ?></p>
				<?php endif; ?>
			</div>

			<?php if(!$enabled) : ?>
				<p class="gt3ai-note"><?php esc_html_e('Access is off. Turn it on in step 1 before you connect an app.', 'gt3pg'); ?></p>
			<?php endif; ?>

			<?php if(OAuth::supported()) : ?>
				<h3 class="gt3ai-subhead"><?php echo $apps ? esc_html__('Connect another app', 'gt3pg') : esc_html__('Connect an app', 'gt3pg'); ?></h3>
				<?php $this->render_tabs('app', $this->app_panels($https), $https ? 'claude' : 'claude-code', $https); ?>
			<?php endif; ?>

			<details class="gt3ai-keybox" id="gt3ai-keys"<?php echo $fresh_key || $open_keys || !OAuth::supported() ? ' open' : ''; ?>>
				<summary class="gt3ai-btn is-ghost">
					<?php echo $this->icon('key', 16); ?>
					<span><?php esc_html_e('Connect with a key instead', 'gt3pg'); ?></span>
					<?php if($keys) : ?>
						<span class="gt3ai-count is-small"><?php echo (int) count($keys); ?></span>
					<?php endif; ?>
				</summary>
				<div class="gt3ai-keybox__body">
					<?php $this->render_keys($user, $fresh_key, $keys); ?>
				</div>
			</details>
		</section>
		<?php
	}

	private function app_panels($https){
		$endpoint = OAuth::mcp_url();
		$name     = $this->server_name();
		$signin   = __('Sign in to WordPress when the app asks, choose what it may do and click Allow.', 'gt3pg');
		$cursor   = 'cursor://anysphere.cursor-deeplink/mcp/install?'.http_build_query(array(
			'name'   => $name,
			'config' => base64_encode(wp_json_encode(array( 'url' => $endpoint ), JSON_UNESCAPED_SLASHES)),
		), '', '&', PHP_QUERY_RFC3986);

		return array(
			'claude-code' => array(
				'label'  => __('Claude Code', 'gt3pg'),
				'letter' => 'C',
				'tint'   => '#c6f432',
				'cloud'  => false,
				'steps'  => array(
					array( 'text' => __('Run this once in a terminal on this computer.', 'gt3pg'), 'code' => sprintf('claude mcp add --transport http %s %s', $name, $endpoint) ),
					array( 'html' => sprintf(esc_html__('Then type %1$s in Claude Code, pick %2$s and choose Authenticate.', 'gt3pg'), '<code>/mcp</code>', '<code>'.esc_html($name).'</code>') ),
					array( 'text' => $signin ),
				),
				'note'   => __('Claude Code runs on your computer, so it can reach this site.', 'gt3pg'),
			),
			'cursor'      => array(
				'label'  => __('Cursor', 'gt3pg'),
				'letter' => 'Cu',
				'tint'   => '#9cc9ff',
				'cloud'  => false,
				'steps'  => array(
					array( 'text' => __('Click the button. Cursor opens and asks to install the server.', 'gt3pg'), 'link' => array( __('Add to Cursor', 'gt3pg'), $cursor ) ),
					array( 'text' => __('Or add it to ~/.cursor/mcp.json yourself.', 'gt3pg'), 'code' => wp_json_encode(array( 'mcpServers' => array( $name => array( 'url' => $endpoint ) ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ),
					array( 'text' => __('Open Settings, MCP and click Needs login next to the server.', 'gt3pg').' '.$signin ),
				),
				'note'   => __('Cursor runs on your computer, so it can reach this site.', 'gt3pg'),
			),
			'claude'      => array(
				'label'  => __('Claude', 'gt3pg'),
				'letter' => 'Cl',
				'tint'   => '#ff9a80',
				'cloud'  => true,
				'steps'  => array(
					array( 'text' => __('In Claude, open Settings, then Connectors, and choose Add custom connector.', 'gt3pg') ),
					array( 'text' => __('Paste the address, click Add, then Connect.', 'gt3pg'), 'code' => $endpoint ),
					array( 'text' => $signin ),
				),
				'note'   => __('Works in Claude on the web, on desktop and on your phone. On Team and Enterprise plans an owner adds the connector first.', 'gt3pg'),
			),
			'chatgpt'     => array(
				'label'  => __('ChatGPT', 'gt3pg'),
				'letter' => 'G',
				'tint'   => '#bfaeff',
				'cloud'  => true,
				'steps'  => array(
					array( 'text' => __('In ChatGPT, open Plugins in the sidebar, choose Add, then Add custom MCP server.', 'gt3pg') ),
					array( 'text' => __('Paste the address and keep OAuth as the sign-in method.', 'gt3pg'), 'code' => $endpoint ),
					array( 'text' => $signin ),
				),
				'note'   => __('Needs a paid ChatGPT plan. In older versions the option is under Settings, Apps, Advanced settings, after turning on Developer mode.', 'gt3pg'),
			),
			'other'       => array(
				'label'  => __('Other apps', 'gt3pg'),
				'letter' => '+',
				'tint'   => '#ffffff',
				'cloud'  => null,
				'steps'  => array(
					array( 'text' => __('In your app, add a remote MCP server (HTTP).', 'gt3pg') ),
					array( 'text' => __('Paste this address and choose OAuth if the app asks how to sign in.', 'gt3pg'), 'code' => $endpoint ),
					array( 'text' => $signin ),
				),
				'note'   => $https ? __('Any app that supports MCP over HTTP can connect.', 'gt3pg') : __('Any app that supports MCP over HTTP can connect. A cloud app also needs a public https address.', 'gt3pg'),
			),
		);
	}

	private function render_tabs($group, $panels, $selected, $https = true, $secret = array()){
		if(!isset($panels[$selected])) {
			reset($panels);
			$selected = key($panels);
		}
		?>
		<div class="gt3ai-connect">
			<div class="gt3ai-tabs" role="tablist" aria-orientation="vertical" aria-label="<?php esc_attr_e('AI app', 'gt3pg'); ?>">
				<?php foreach($panels as $slug => $panel) : ?>
					<?php
					$on = $slug === $selected;
					if('key' === $group) {
						$avail = '';
					} elseif(null === $panel['cloud']) {
						$avail = __('Any app with MCP', 'gt3pg');
					} else {
						$avail = $panel['cloud'] && !$https ? __('Needs https', 'gt3pg') : __('Works on this site', 'gt3pg');
					}
					?>
					<button type="button" role="tab" class="gt3ai-tab" id="gt3ai-tab-<?php echo esc_attr($group.'-'.$slug); ?>" aria-controls="gt3ai-panel-<?php echo esc_attr($group.'-'.$slug); ?>" aria-selected="<?php echo $on ? 'true' : 'false'; ?>" tabindex="<?php echo $on ? '0' : '-1'; ?>">
						<span class="gt3ai-tab__avatar<?php echo '#ffffff' === $panel['tint'] ? ' is-outline' : ''; ?>" style="--tint: <?php echo esc_attr($panel['tint']); ?>" aria-hidden="true"><?php echo esc_html($panel['letter']); ?></span>
						<span class="gt3ai-tab__text"><span class="gt3ai-tab__name"><?php echo esc_html($panel['label']); ?></span><?php if($avail) : ?><span class="gt3ai-tab__avail<?php echo $panel['cloud'] && !$https ? ' is-warn' : ''; ?>"><?php echo esc_html($avail); ?></span><?php endif; ?></span>
					</button>
				<?php endforeach; ?>
			</div>
			<?php foreach($panels as $slug => $panel) : ?>
				<?php $blocked = $panel['cloud'] && !$https; ?>
				<div class="gt3ai-panel" role="tabpanel" tabindex="0" id="gt3ai-panel-<?php echo esc_attr($group.'-'.$slug); ?>" aria-labelledby="gt3ai-tab-<?php echo esc_attr($group.'-'.$slug); ?>"<?php echo $slug === $selected ? '' : ' hidden'; ?>>
					<div class="gt3ai-panel__head">
						<h4><?php echo esc_html(isset($panel['title']) ? $panel['title'] : ('other' === $slug ? __('Connect another app', 'gt3pg') : sprintf(__('Connect %s', 'gt3pg'), $panel['label']))); ?></h4>
						<?php if('key' !== $group) : ?>
							<span class="gt3ai-tag <?php echo $blocked ? 'is-amber' : 'is-lime'; ?>"><?php echo $blocked ? esc_html__('Needs https', 'gt3pg') : esc_html__('Works on this site', 'gt3pg'); ?></span>
						<?php endif; ?>
					</div>
					<?php if($blocked) : ?>
						<p class="gt3ai-panel__warn"><?php echo esc_html(sprintf(__('%s is a cloud app. It connects only to public sites with https, so it cannot reach this site yet.', 'gt3pg'), $panel['label'])); ?></p>
					<?php endif; ?>
					<ol class="gt3ai-howto">
						<?php foreach($panel['steps'] as $number => $step) : ?>
							<li>
								<span class="gt3ai-howto__n" aria-hidden="true"><?php echo (int) $number + 1; ?></span>
								<div class="gt3ai-howto__body">
									<span><?php echo isset($step['html']) ? $step['html'] : esc_html($step['text']); ?></span>
									<?php if(!empty($step['code'])) : ?>
										<?php
										$html = esc_html($step['code']);
										foreach($secret as $holder => $value) {
											$html = str_replace(esc_html($holder), '<mark>'.esc_html($value).'</mark>', $html);
										}
										?>
										<div class="gt3ai-code">
											<pre><?php echo $html; ?></pre>
											<button type="button" class="gt3ai-btn is-lime gt3ai-copy"><?php esc_html_e('Copy', 'gt3pg'); ?></button>
										</div>
									<?php endif; ?>
									<?php if(!empty($step['link'])) : ?>
										<a class="gt3ai-btn is-lime gt3ai-howto__link" href="<?php echo esc_url($step['link'][1], array( 'cursor' )); ?>"><?php echo esc_html($step['link'][0]); ?></a>
									<?php endif; ?>
								</div>
							</li>
						<?php endforeach; ?>
					</ol>
					<?php if(!empty($panel['note'])) : ?>
						<p class="gt3ai-panel__note"><?php echo esc_html($panel['note']); ?></p>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private function render_keys($user, $fresh_key, $keys){
		$endpoint     = OAuth::mcp_url();
		$key_holder   = '{{KEY}}';
		$basic_holder = '{{BASIC}}';
		$name         = $this->server_name();

		if(!wp_is_application_passwords_available()) {
			echo '<p class="gt3ai-panel__warn">'.esc_html__('Application Passwords are off on this site, usually because it is not served over HTTPS. Keys cannot be created until they are on.', 'gt3pg').'</p>';

			return;
		}

		if(!$fresh_key) {
			?>
			<div class="gt3ai-keyline">
				<p><?php printf(esc_html__('For apps that cannot open a sign-in window. The key works with the rights of %s, so on a client site create it as a separate Editor.', 'gt3pg'), '<strong>'.esc_html($user->user_login).'</strong>'); ?></p>
				<?php echo $this->form('create_key', $keys ? esc_html__('Create another key', 'gt3pg') : esc_html__('Create a key', 'gt3pg'), 'gt3ai-btn is-ink'); ?>
			</div>
			<?php
		} else {
			$desktop = wp_json_encode(array(
				'mcpServers' => array(
					$name => array(
						'command' => 'npx',
						'args'    => array( '-y', '@automattic/mcp-wordpress-remote@latest' ),
						'env'     => array(
							'WP_API_URL'      => $endpoint,
							'WP_API_USERNAME' => $user->user_login,
							'WP_API_PASSWORD' => $key_holder,
						),
					),
				),
			), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			$basic   = base64_encode($user->user_login.':'.$fresh_key);
			$secret  = array( $key_holder => $fresh_key, $basic_holder => $basic );
			$panels  = array(
				'claude-desktop' => array(
					'label'  => __('Claude Desktop', 'gt3pg'),
					'letter' => 'C',
					'tint'   => '#ff9a80',
					'cloud'  => false,
					'title'  => __('Claude Desktop', 'gt3pg'),
					'steps'  => array(
						array( 'text' => __('Open Settings, Developer, Edit Config. Paste this into the file, inside "mcpServers" if it already has one.', 'gt3pg'), 'code' => $desktop ),
						array( 'text' => __('Save the file and restart Claude. Node.js must be installed.', 'gt3pg') ),
					),
				),
				'cursor'         => array(
					'label'  => __('Cursor', 'gt3pg'),
					'letter' => 'Cu',
					'tint'   => '#9cc9ff',
					'cloud'  => false,
					'title'  => __('Cursor', 'gt3pg'),
					'steps'  => array(
						array( 'text' => __('Open ~/.cursor/mcp.json or Settings, MCP, Add new server, and paste this.', 'gt3pg'), 'code' => $desktop ),
						array( 'text' => __('Restart Cursor. Node.js must be installed.', 'gt3pg') ),
					),
				),
				'claude-code'    => array(
					'label'  => __('Claude Code', 'gt3pg'),
					'letter' => 'C',
					'tint'   => '#c6f432',
					'cloud'  => false,
					'title'  => __('Claude Code', 'gt3pg'),
					'steps'  => array(
						array( 'text' => __('Run this once in your terminal.', 'gt3pg'), 'code' => sprintf('claude mcp add --transport http %s %s --header "Authorization: Basic %s"', $name, $endpoint, $basic_holder) ),
					),
				),
				'other'          => array(
					'label'  => __('Other apps', 'gt3pg'),
					'letter' => '+',
					'tint'   => '#ffffff',
					'cloud'  => null,
					'title'  => __('Other apps', 'gt3pg'),
					'steps'  => array(
						array( 'text' => __('For any MCP app that connects over HTTP and lets you add a header.', 'gt3pg'), 'code' => sprintf("URL: %s\nAuthorization: Basic %s", $endpoint, $basic_holder) ),
					),
				),
			);
			?>
			<p class="gt3ai-keynew"><strong><?php esc_html_e('Your new key is filled in below.', 'gt3pg'); ?></strong> <?php esc_html_e('Copy the settings for your app now. The key is not shown again; if you lose it, revoke it and create another.', 'gt3pg'); ?></p>
			<?php $this->render_tabs('key', $panels, 'claude-desktop', true, $secret); ?>
			<div class="gt3ai-check">
				<button type="button" class="gt3ai-btn is-ink gt3ai-check__button" data-endpoint="<?php echo esc_url($endpoint); ?>" data-auth="<?php echo esc_attr('Basic '.$basic); ?>"><?php esc_html_e('Check connection', 'gt3pg'); ?></button>
				<span class="gt3ai-check__result" role="status"></span>
			</div>
			<?php
		}

		if($keys) {
			?>
			<ul class="gt3ai-keylist" aria-label="<?php esc_attr_e('Keys in use', 'gt3pg'); ?>">
				<?php foreach($keys as $key) : ?>
					<?php $created = trim(str_replace(self::KEY_PREFIX, '', $key['name']), ' ()'); ?>
					<li>
						<span class="gt3ai-keylist__icon" aria-hidden="true"><?php echo $this->icon('key', 16); ?></span>
						<span class="gt3ai-keylist__text">
							<strong><?php echo esc_html($created ? sprintf(__('Key created %s', 'gt3pg'), $created) : $key['name']); ?></strong>
							<span><?php echo $key['last_used'] ? esc_html(sprintf(__('Last used %s ago', 'gt3pg'), human_time_diff($key['last_used']))) : esc_html__('Not used yet', 'gt3pg'); ?></span>
						</span>
						<?php echo $this->form('revoke_key', esc_html__('Revoke', 'gt3pg'), 'gt3ai-btn is-danger', array( 'uuid' => $key['uuid'] )); ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php
		}
	}

	private function font_url($font, $subset){
		return plugins_url('assets/fonts/'.$font.'-'.$subset.'-wght-normal.woff2', dirname(__DIR__).'/plugin.php');
	}

	private function font_faces(){
		$ranges = array(
			'latin'     => 'U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD',
			'latin-ext' => 'U+0100-02BA,U+02BD-02C5,U+02C7-02CC,U+02CE-02D7,U+02DD-02FF,U+0304,U+0308,U+0329,U+1D00-1DBF,U+1E00-1E9F,U+1EF2-1EFF,U+2020,U+20A0-20AB,U+20AD-20C0,U+2113,U+2C60-2C7F,U+A720-A7FF',
			'cyrillic'  => 'U+0301,U+0400-045F,U+0490-0491,U+04B0-04B1,U+2116',
		);
		$families = array(
			'Geist'               => array('geist', '100 900', array('latin', 'latin-ext', 'cyrillic')),
			'Geist Mono'          => array('geist-mono', '100 900', array('latin', 'latin-ext', 'cyrillic')),
			'Bricolage Grotesque' => array('bricolage-grotesque', '200 800', array('latin', 'latin-ext')),
		);
		$css = '';
		foreach($families as $family => $font) {
			foreach($font[2] as $subset) {
				$css .= sprintf(
					'@font-face{font-family:"%s";font-style:normal;font-display:block;font-weight:%s;src:url(%s) format("woff2-variations"),url(%s) format("woff2");unicode-range:%s}',
					$family, $font[1],
					esc_url($this->font_url($font[0], $subset)),
					esc_url($this->font_url($font[0], $subset)),
					$ranges[$subset]
				);
			}
		}
		return $css;
	}

	public function print_styles(){
		$preload = array( array( 'geist', 'latin' ), array( 'bricolage-grotesque', 'latin' ), array( 'geist-mono', 'latin' ) );
		if(in_array(strtok(get_user_locale(), '_'), array( 'ru', 'uk', 'be', 'bg', 'sr', 'mk', 'kk', 'ky', 'tg', 'mn' ), true)) {
			$preload[] = array( 'geist', 'cyrillic' );
			$preload[] = array( 'geist-mono', 'cyrillic' );
		}
		foreach($preload as $font) {
			printf('<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>'."\n", esc_url($this->font_url($font[0], $font[1])));
		}
		?>
		<style>
			<?php echo $this->font_faces(); ?>

			#wpcontent { background: #f2f2ef; }
			.gt3ai { --ink: #0e0f0c; --ink-2: #1c1d19; --ink-3: #2a2b26; --paper: #f2f2ef; --wash: #e6e5de; --muted: #5c5e57; --soft: #c9cbc0; --lime: #c6f432; --amber: #ffb020; --cream: #ffe9b0; --red: #c02626; --grey: #8b8d84; --display: "Bricolage Grotesque", Geist, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; --mono: "Geist Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; box-sizing: border-box; display: flex; flex-direction: column; gap: 16px; max-width: 1232px; margin: 20px auto 56px; padding: 0 20px 0 0; color: var(--ink); font: 14px/1.5 Geist, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
			.gt3ai *, .gt3ai *::before, .gt3ai *::after { box-sizing: border-box; }
			.gt3ai :where(p, ul, ol, li, h1, h2, h3, h4) { margin: 0; padding: 0; color: inherit; font-size: inherit; line-height: inherit; }
			.gt3ai :where(ul, ol) { list-style: none; }
			.gt3ai :where(a) { color: inherit; }
			.gt3ai :where(a):hover { color: inherit; }
			.gt3ai [hidden] { display: none !important; }
			.gt3ai a:focus, .gt3ai button:focus { box-shadow: none; outline: none; }
			.gt3ai a:focus-visible, .gt3ai button:focus-visible, .gt3ai summary:focus-visible, .gt3ai [tabindex]:focus-visible { outline: 2px solid var(--ink); outline-offset: 3px; }
			.gt3ai-hero a:focus-visible, .gt3ai-panel :focus-visible, .gt3ai-panel:focus-visible { outline-color: var(--lime); }
			.gt3ai code { padding: 1px 6px; border-radius: 6px; background: var(--ink-3); color: var(--lime); font: 500 13px var(--mono); }
			.gt3ai-mono { font: 500 16px var(--mono); }
			.gt3ai-sprite { position: absolute; width: 0; height: 0; overflow: hidden; }

			.gt3ai-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; margin: 0; padding: 0 18px; border: 0; border-radius: 999px; font: 600 14px/1.2 inherit; font-family: inherit; text-decoration: none; cursor: pointer; transition: background .15s, box-shadow .15s, transform .15s; }
			.gt3ai a.gt3ai-btn:focus { border-radius: 999px; }
			.gt3ai-btn:active { transform: scale(.97); }
			.gt3ai-btn.is-ghost { background: var(--paper); color: var(--ink); }
			.gt3ai-btn.is-ghost:hover { background: var(--wash); color: var(--ink); }
			.gt3ai-btn.is-ink { background: var(--ink); color: #fff; }
			.gt3ai-btn.is-ink:hover { background: #34352f; color: #fff; }
			.gt3ai-btn.is-lime { background: var(--lime); color: var(--ink); font-weight: 700; }
			.gt3ai-btn.is-lime:hover { background: #dcff66; color: var(--ink); }
			.gt3ai-btn.is-soft { background: #fff; color: var(--ink); }
			.gt3ai-btn.is-soft:hover { box-shadow: inset 0 0 0 2px var(--ink); }
			.gt3ai-btn.is-danger { background: #fff; color: var(--red); }
			.gt3ai-btn.is-danger:hover { background: var(--red); color: #fff; }
			.gt3ai-btn.is-red { background: var(--red); color: #fff; }
			.gt3ai-btn.is-red:hover { background: #9f1d1d; color: #fff; }
			.gt3ai-recheck svg { transition: transform .6s cubic-bezier(.2, .8, .2, 1); }
			.gt3ai-recheck:hover svg, .gt3ai-recheck:focus-visible svg { transform: rotate(360deg); }
			.gt3ai-btn.is-busy { pointer-events: none; opacity: .8; }
			.gt3ai-btn.is-busy::before { content: ''; width: 14px; height: 14px; border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: gt3ai-spin .8s linear infinite; }
			.gt3ai-form { display: contents; }

			.gt3ai-hero { display: flex; flex-direction: column; gap: 36px; padding: 40px; border-radius: 32px; background: var(--ink); color: var(--paper); }
			.gt3ai-hero__top { display: flex; flex-wrap: wrap; align-items: center; gap: 32px 48px; }
			.gt3ai-hero__text { flex: 999 1 440px; min-width: 0; display: flex; flex-direction: column; align-items: flex-start; gap: 20px; }
			.gt3ai-pill { display: inline-flex; align-items: center; gap: 10px; padding: 6px 14px 6px 10px; border-radius: 999px; background: var(--ink-2); font-size: 13px; font-weight: 500; }
			.gt3ai-pill__dot { width: 8px; height: 8px; border-radius: 50%; background: var(--grey); }
			.gt3ai-pill__dot.is-on { background: var(--lime); animation: gt3ai-ping 1.8s ease-out infinite; }
			.gt3ai .gt3ai-hero__title { font: 700 clamp(36px, 5vw, 64px)/.98 var(--display); letter-spacing: -.03em; text-wrap: balance; color: var(--paper); }
			.gt3ai-hero__lead { max-width: 520px; color: var(--soft); font-size: 16px; text-wrap: pretty; }
			.gt3ai-mosaic { flex: 1 1 400px; min-width: 0; display: grid; grid-template-columns: repeat(3, 1fr); grid-auto-rows: 104px; gap: 10px; transition: opacity .3s, filter .3s; }
			.gt3ai-mosaic.is-off { opacity: .45; filter: grayscale(1); }
			.gt3ai-tile { position: relative; overflow: hidden; border-radius: 14px; animation: 39s linear infinite; }
			.gt3ai-tile svg { position: absolute; inset: 0; display: block; width: 100%; height: 100%; }
			.gt3ai-tile__back { opacity: var(--o, 0); }
			.gt3ai-tile.is-a { animation-name: gt3ai-flip-a; }
			.gt3ai-tile.is-b { animation-name: gt3ai-flip-b; }
			.gt3ai-tile.is-c { animation-name: gt3ai-flip-c; }
			.gt3ai-mosaic:hover .gt3ai-tile, .gt3ai-mosaic.is-off .gt3ai-tile { animation-play-state: paused; }
			.gt3ai-nav { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr)); gap: 10px; }
			.gt3ai .gt3ai-nav__item { display: flex; align-items: center; gap: 14px; padding: 14px 18px; border-radius: 18px; background: var(--ink-2); color: var(--paper); text-decoration: none; transition: transform .18s, background .18s; }
			.gt3ai .gt3ai-nav__item:hover { background: var(--ink-3); color: var(--paper); transform: translateY(-2px); }
			.gt3ai-nav__num { flex: none; font: 700 28px/1 var(--display); color: var(--lime); }
			.gt3ai-nav__text { flex: 1; min-width: 0; display: flex; flex-direction: column; }
			.gt3ai-nav__label { font-weight: 600; }
			.gt3ai-nav__status { color: var(--soft); font-size: 13px; }

			.gt3ai-section { display: flex; flex-direction: column; gap: 24px; padding: 32px; border-radius: 32px; background: #fff; scroll-margin-top: 48px; }
			.gt3ai-shead { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px 24px; }
			.gt3ai-shead__title { display: flex; align-items: flex-end; gap: 20px; min-width: 0; }
			.gt3ai-shead__title > div { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
			.gt3ai-shead__num { font: 800 72px/.8 var(--display); letter-spacing: -.04em; }
			.gt3ai .gt3ai-shead h2 { font: 700 30px/1.05 var(--display); letter-spacing: -.02em; }
			.gt3ai-shead p { max-width: 640px; color: var(--muted); }
			.gt3ai-toast { padding: 12px 16px; border-radius: 16px; background: var(--lime); font-weight: 600; animation: gt3ai-reveal .28s cubic-bezier(.2, .7, .2, 1); }
			.gt3ai-toast.is-error { background: #ffd9d2; color: #7a1414; }
			.gt3ai-shead .gt3ai-toast { padding: 8px 14px; }

			.gt3ai-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(280px, 100%), 1fr)); gap: 12px; }
			.gt3ai-card { display: flex; flex-direction: column; gap: 16px; padding: 22px; border-radius: 22px; background: var(--paper); }
			.gt3ai-card.is-warn { background: var(--cream); }
			.gt3ai-card.is-missing { background: #ffd9d2; }
			.gt3ai-card__top { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
			.gt3ai-badge { display: inline-flex; align-items: center; gap: 8px; min-height: 40px; padding: 0 16px 0 12px; border-radius: 999px; background: var(--ink); color: var(--lime); font-size: 15px; font-weight: 600; }
			.gt3ai-badge svg { stroke-width: 3; }
			.gt3ai-card.is-warn .gt3ai-badge { color: var(--amber); }
			.gt3ai-card.is-missing .gt3ai-badge { color: #ff8a70; }
			.gt3ai-tag { flex: none; padding: 4px 10px; border: 1.5px solid var(--ink); border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
			.gt3ai-tag.is-dashed { border-style: dashed; }
			.gt3ai-tag.is-lime, .gt3ai-tag.is-amber { border: 0; color: var(--ink); background: var(--lime); }
			.gt3ai-tag.is-amber { background: var(--amber); }
			.gt3ai-card__body { display: flex; flex-direction: column; gap: 6px; }
			.gt3ai .gt3ai-card h3 { font-size: 20px; font-weight: 600; letter-spacing: -.01em; }
			.gt3ai-card p { color: var(--muted); }
			.gt3ai-card.is-warn p { color: #4a3a10; }
			.gt3ai-card.is-missing p { color: #5a1a10; }
			.gt3ai-card__note { margin-top: auto; font-weight: 600; }
			.gt3ai-card .gt3ai-btn { align-self: flex-start; margin-top: auto; }

			.gt3ai-strip { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px 24px; padding: 22px 26px; border-radius: 22px; background: #fff; outline: 2px dashed var(--grey); outline-offset: -2px; transition: background .25s; }
			.gt3ai-strip.is-on { background: var(--lime); outline: 0; }
			.gt3ai-strip__text { flex: 1 1 320px; min-width: 0; display: flex; flex-direction: column; }
			.gt3ai-strip__text strong, .gt3ai-strip__word { font: 700 24px/1.15 var(--display); letter-spacing: -.02em; }
			.gt3ai-strip__text span { color: var(--ink-3); }
			.gt3ai-strip__word { flex: none; }
			.gt3ai-switch { position: relative; flex: none; width: 84px; height: 48px; margin: 0; padding: 0; border: 0; border-radius: 999px; background: var(--grey); cursor: pointer; transition: background .25s; }
			.gt3ai-switch[aria-checked="true"] { background: var(--ink); }
			.gt3ai-switch[aria-disabled="true"] { cursor: not-allowed; opacity: .5; }
			.gt3ai-switch__knob { position: absolute; top: 5px; left: 5px; width: 38px; height: 38px; border-radius: 50%; background: #fff; transition: transform .25s cubic-bezier(.3, 1.4, .5, 1), box-shadow .18s; }
			.gt3ai-switch[aria-checked="true"] .gt3ai-switch__knob { transform: translateX(36px); }
			.gt3ai-switch:not([aria-disabled="true"]):hover .gt3ai-switch__knob { box-shadow: 0 0 0 6px rgba(255, 255, 255, .4); }

			.gt3ai-apps { display: flex; flex-direction: column; gap: 12px; }
			.gt3ai-apps__head { display: flex; align-items: center; gap: 10px; }
			.gt3ai .gt3ai-apps__head h3, .gt3ai .gt3ai-subhead { font: 700 22px/1.2 var(--display); letter-spacing: -.02em; }
			.gt3ai-subhead { padding-top: 24px; border-top: 1px solid var(--wash); }
			.gt3ai-count { display: inline-grid; place-items: center; min-width: 28px; height: 28px; padding: 0 8px; border-radius: 999px; background: var(--ink); color: var(--lime); font-weight: 700; font-size: 14px; }
			.gt3ai-count.is-small { min-width: 22px; height: 22px; font-size: 12px; }
			.gt3ai-applist { display: flex; flex-direction: column; gap: 8px; }
			.gt3ai-app { display: flex; flex-direction: column; gap: 14px; padding: 14px 14px 14px 16px; border-radius: 20px; background: var(--paper); }
			.gt3ai-app__row { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 16px; }
			.gt3ai-app__avatar { flex: none; display: grid; place-items: center; width: 44px; height: 44px; border-radius: 14px; background: var(--ink); color: var(--lime); font: 700 20px var(--display); }
			.gt3ai-app__text { flex: 1 1 220px; min-width: 0; display: flex; flex-direction: column; }
			.gt3ai-app__text strong { font-size: 16px; font-weight: 600; }
			.gt3ai-app__line { display: inline-flex; align-items: center; gap: 8px; color: var(--ink-3); font-size: 13px; }
			.gt3ai-dot { flex: none; width: 8px; height: 8px; border-radius: 50%; background: var(--grey); }
			.gt3ai-dot.is-on { background: #1f8a3b; }
			.gt3ai-app__used { flex: none; color: var(--muted); font-size: 13px; }
			.gt3ai-confirm { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px 16px; padding-top: 14px; border-top: 1px solid #d8d7cf; animation: gt3ai-reveal .28s cubic-bezier(.2, .7, .2, 1); }
			.gt3ai-confirm > span { flex: 1 1 300px; }
			.gt3ai-confirm__actions { display: flex; flex-wrap: wrap; gap: 8px; }
			.gt3ai-empty, .gt3ai-note { padding: 14px 18px; border-radius: 16px; background: var(--paper); }
			.gt3ai-note { background: var(--wash); font-weight: 500; }

			.gt3ai-connect { display: flex; flex-wrap: wrap; align-items: stretch; gap: 12px; }
			.gt3ai-tabs { flex: 1 1 200px; min-width: 0; display: flex; flex-direction: column; gap: 8px; }
			.gt3ai-tab { display: flex; align-items: center; gap: 12px; min-height: 60px; margin: 0; padding: 10px 14px; border: 0; border-radius: 18px; background: var(--paper); color: var(--ink); font-family: inherit; text-align: left; cursor: pointer; transition: background .18s, color .18s, box-shadow .18s; }
			.gt3ai-tab:hover { box-shadow: inset 0 0 0 2px var(--ink); }
			.gt3ai-tab[aria-selected="true"] { background: var(--ink); color: var(--paper); box-shadow: none; }
			.gt3ai-tab__avatar { flex: none; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 12px; background: var(--tint); color: var(--ink); font: 700 16px var(--display); }
			.gt3ai-tab__avatar.is-outline { box-shadow: inset 0 0 0 1.5px var(--ink); }
			.gt3ai-tab[aria-selected="true"] .gt3ai-tab__avatar.is-outline { box-shadow: none; }
			.gt3ai-tab__text { flex: 1; min-width: 0; display: flex; flex-direction: column; }
			.gt3ai-tab__name { font-size: 15px; font-weight: 600; }
			.gt3ai-tab__avail { color: var(--muted); font-size: 12px; }
			.gt3ai-tab__avail.is-warn { color: #7a4b00; }
			.gt3ai-tab[aria-selected="true"] .gt3ai-tab__avail { color: var(--soft); }
			.gt3ai-panel { flex: 999 1 380px; min-width: 0; display: flex; flex-direction: column; gap: 18px; padding: 26px; border-radius: 24px; background: var(--ink); color: var(--paper); animation: gt3ai-reveal .28s cubic-bezier(.2, .7, .2, 1); }
			.gt3ai-panel__head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 12px; }
			.gt3ai .gt3ai-panel__head h4 { font: 700 24px/1.2 var(--display); letter-spacing: -.02em; }
			.gt3ai-panel__warn { padding: 12px 14px; border-radius: 14px; background: var(--cream); color: #2a2000; font-size: 13px; }
			.gt3ai-panel__note { color: var(--soft); font-size: 13px; }
			.gt3ai-howto { display: flex; flex-direction: column; gap: 16px; }
			.gt3ai-howto > li { display: flex; align-items: flex-start; gap: 14px; }
			.gt3ai-howto__n { flex: none; display: grid; place-items: center; width: 30px; height: 30px; border-radius: 50%; background: var(--ink-3); color: var(--lime); font: 500 13px var(--mono); }
			.gt3ai-howto__body { flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: flex-start; gap: 10px; padding-top: 4px; font-size: 15px; }
			.gt3ai-code { align-self: stretch; display: flex; align-items: flex-start; gap: 8px; }
			.gt3ai-code pre { flex: 1; min-width: 0; margin: 0; padding: 13px 14px; border: 1px solid #3a3b35; border-radius: 14px; background: var(--ink-2); color: var(--paper); font: 13px/1.55 var(--mono); white-space: pre-wrap; overflow-wrap: anywhere; }
			.gt3ai-code mark { padding: 0 3px; border-radius: 4px; background: var(--lime); color: var(--ink); }
			.gt3ai-code .gt3ai-btn { flex: none; align-self: stretch; min-width: 116px; min-height: 48px; max-height: 120px; border-radius: 14px; }

			.gt3ai-keybox { display: flex; flex-direction: column; gap: 10px; }
			.gt3ai-keybox > summary { align-self: flex-start; list-style: none; }
			.gt3ai-keybox > summary::-webkit-details-marker { display: none; }
			.gt3ai-keybox__body { display: flex; flex-direction: column; gap: 16px; margin-top: 10px; padding: 18px; border-radius: 22px; background: var(--paper); }
			.gt3ai-keyline { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px 16px; }
			.gt3ai-keyline p { flex: 1 1 280px; color: var(--ink-3); }
			.gt3ai-keynew { padding: 12px 14px; border-radius: 14px; background: var(--cream); }
			.gt3ai-check { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
			.gt3ai-check__result.is-ok { color: #1f6b2e; font-weight: 600; }
			.gt3ai-check__result.is-error { color: var(--red); font-weight: 600; }
			.gt3ai-keylist { display: flex; flex-direction: column; gap: 6px; }
			.gt3ai-keylist li { display: flex; align-items: center; gap: 12px; padding: 10px 10px 10px 12px; border-radius: 16px; background: #fff; }
			.gt3ai-keylist__icon { flex: none; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 12px; background: var(--paper); }
			.gt3ai-keylist__text { flex: 1; min-width: 0; display: flex; flex-direction: column; }
			.gt3ai-keylist__text span { color: var(--muted); font-size: 13px; }

			.gt3ai-pro { display: flex; align-items: center; justify-content: space-between; gap: 32px; padding: 32px 40px; border-radius: 32px; background: var(--ink); color: var(--paper); }
			.gt3ai .gt3ai-pro h2 { margin-bottom: 8px; font: 700 30px/1.05 var(--display); letter-spacing: -.02em; color: var(--paper); }
			.gt3ai .gt3ai-pro p { max-width: 70ch; color: var(--soft); }
			.gt3ai-copy svg { stroke-width: 3; }
			.gt3ai-pro .gt3ai-btn { flex: none; white-space: nowrap; }

			@keyframes gt3ai-flip-a { 0% { transform: perspective(520px) rotateY(0) scale(1); --o: 0; } 1.923% { transform: perspective(520px) rotateY(180deg) scale(1.12); --o: 1; } 3.846%, 50% { transform: perspective(520px) rotateY(360deg) scale(1); --o: 1; } 51.923% { transform: perspective(520px) rotateY(540deg) scale(1.12); --o: 0; } 53.846%, 100% { transform: perspective(520px) rotateY(720deg) scale(1); --o: 0; } }
			@keyframes gt3ai-flip-b { 0%, 16.667% { transform: perspective(520px) rotateY(0) scale(1); --o: 0; } 18.59% { transform: perspective(520px) rotateY(180deg) scale(1.12); --o: 1; } 20.513%, 66.667% { transform: perspective(520px) rotateY(360deg) scale(1); --o: 1; } 68.59% { transform: perspective(520px) rotateY(540deg) scale(1.12); --o: 0; } 70.513%, 100% { transform: perspective(520px) rotateY(720deg) scale(1); --o: 0; } }
			@keyframes gt3ai-flip-c { 0%, 33.333% { transform: perspective(520px) rotateY(0) scale(1); --o: 0; } 35.256% { transform: perspective(520px) rotateY(180deg) scale(1.12); --o: 1; } 37.179%, 83.333% { transform: perspective(520px) rotateY(360deg) scale(1); --o: 1; } 85.256% { transform: perspective(520px) rotateY(540deg) scale(1.12); --o: 0; } 87.179%, 100% { transform: perspective(520px) rotateY(720deg) scale(1); --o: 0; } }
			@keyframes gt3ai-ping { from { box-shadow: 0 0 0 0 rgba(198, 244, 50, .6); } to { box-shadow: 0 0 0 10px rgba(198, 244, 50, 0); } }
			@keyframes gt3ai-spin { to { transform: rotate(360deg); } }
			@keyframes gt3ai-reveal { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
			@media (max-width: 782px) {
				.gt3ai { margin-top: 12px; padding-right: 10px; }
				.gt3ai-hero, .gt3ai-section, .gt3ai-pro { padding: 24px 20px; border-radius: 24px; }
				.gt3ai-shead__num { font-size: 52px; }
				.gt3ai-mosaic { grid-auto-rows: 72px; }
			}
			@media (max-width: 600px) {
				.gt3ai-mosaic { display: none; }
				.gt3ai-shead__title, .gt3ai-pro { align-items: flex-start; flex-direction: column; gap: 8px; }
			}
			@media (prefers-reduced-motion: reduce) {
				.gt3ai-tile, .gt3ai-pill__dot.is-on, .gt3ai-toast, .gt3ai-panel, .gt3ai-confirm, .gt3ai-btn.is-busy::before { animation: none; }
				.gt3ai .gt3ai-nav__item:hover, .gt3ai-btn:active { transform: none; }
				.gt3ai-switch__knob, .gt3ai-strip, .gt3ai-mosaic, .gt3ai-recheck svg { transition: none; }
			}
		</style>
		<?php
	}

	private function render_script(){
		?>
		<script>
			(function () {
				var root = document.querySelector('.gt3ai');
				if (!root) return;

				if (window.history && window.URL && /[?&]notice=/.test(location.search)) {
					var url = new URL(location.href);
					url.searchParams.delete('notice');
					history.replaceState(null, '', url.toString());
				}

				function copy(text) {
					if (navigator.clipboard && window.isSecureContext) {
						return navigator.clipboard.writeText(text);
					}
					return new Promise(function (resolve, reject) {
						var area = document.createElement('textarea');
						area.value = text;
						area.setAttribute('readonly', '');
						area.style.position = 'fixed';
						area.style.opacity = '0';
						document.body.appendChild(area);
						area.select();
						var ok = document.execCommand('copy');
						document.body.removeChild(area);
						ok ? resolve() : reject();
					});
				}

				root.addEventListener('click', function (event) {
					var button = event.target.closest('.gt3ai-copy');
					if (button) {
						if (!button.dataset.label) button.dataset.label = button.textContent;
						copy(button.parentNode.querySelector('pre').textContent).then(function () {
							button.innerHTML = <?php echo wp_json_encode($this->icon('check', 16).esc_html__('Copied', 'gt3pg')); ?>;
							clearTimeout(button.gt3aiTimer);
							button.gt3aiTimer = setTimeout(function () { button.textContent = button.dataset.label; }, 1800);
						});
						return;
					}
					var ask = event.target.closest('.gt3ai-ask');
					if (ask) {
						var box = document.getElementById(ask.getAttribute('aria-controls'));
						box.hidden = false;
						ask.hidden = true;
						ask.setAttribute('aria-expanded', 'true');
						box.querySelector('.gt3ai-keep').focus();
						return;
					}
					var keep = event.target.closest('.gt3ai-keep');
					if (keep) {
						var confirm = keep.closest('.gt3ai-confirm');
						var opener = root.querySelector('[aria-controls="' + confirm.id + '"]');
						confirm.hidden = true;
						opener.hidden = false;
						opener.setAttribute('aria-expanded', 'false');
						opener.focus();
					}
				});

				root.addEventListener('submit', function (event) {
					var button = event.target.querySelector('button[type="submit"]');
					if (button && !button.classList.contains('gt3ai-switch')) {
						button.classList.add('is-busy');
					}
				});

				root.querySelectorAll('.gt3ai-fix[data-busy]').forEach(function (link) {
					link.addEventListener('click', function (event) {
						if (link.classList.contains('is-busy')) {
							event.preventDefault();
							return;
						}
						link.classList.add('is-busy');
						link.textContent = link.dataset.busy;
					});
				});

				root.querySelectorAll('.gt3ai-tabs').forEach(function (list) {
					var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
					function select(tab) {
						tabs.forEach(function (other) {
							var on = other === tab;
							other.setAttribute('aria-selected', on ? 'true' : 'false');
							other.tabIndex = on ? 0 : -1;
							document.getElementById(other.getAttribute('aria-controls')).hidden = !on;
						});
					}
					tabs.forEach(function (tab, index) {
						tab.addEventListener('click', function () { select(tab); });
						tab.addEventListener('keydown', function (event) {
							var keys = {ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1};
							var next = null;
							if (keys[event.key]) next = tabs[(index + keys[event.key] + tabs.length) % tabs.length];
							if (event.key === 'Home') next = tabs[0];
							if (event.key === 'End') next = tabs[tabs.length - 1];
							if (!next) return;
							event.preventDefault();
							select(next);
							next.focus();
						});
					});
				});

				var check = root.querySelector('.gt3ai-check__button');
				if (!check) return;
				check.addEventListener('click', function () {
					var out = root.querySelector('.gt3ai-check__result');
					out.className = 'gt3ai-check__result';
					out.textContent = <?php echo wp_json_encode(__('Checking…', 'gt3pg')); ?>;
					fetch(check.dataset.endpoint, {
						method: 'POST',
						credentials: 'omit',
						headers: {
							'Authorization': check.dataset.auth,
							'Content-Type': 'application/json',
							'Accept': 'application/json, text/event-stream'
						},
						body: JSON.stringify({jsonrpc: '2.0', id: 1, method: 'initialize', params: {protocolVersion: '2025-11-25', capabilities: {}, clientInfo: {name: 'gt3-check', version: '1'}}})
					}).then(function (response) {
						if (response.status === 401 || response.status === 403) {
							out.classList.add('is-error');
							out.textContent = <?php echo wp_json_encode(__('The site rejected the key. Your server may be dropping the Authorization header: ask your host to pass it through to PHP.', 'gt3pg')); ?>;
							return;
						}
						return response.json().then(function (data) {
							var ok = data && data.result;
							out.classList.add(ok ? 'is-ok' : 'is-error');
							out.textContent = ok
								? <?php echo wp_json_encode(__('Connected. Your app can sign in with these settings.', 'gt3pg')); ?>
								: <?php echo wp_json_encode(__('The site answered, but not as expected:', 'gt3pg')); ?> + ' ' + JSON.stringify(data).slice(0, 160);
						});
					}).catch(function (error) {
						out.classList.add('is-error');
						out.textContent = <?php echo wp_json_encode(__('The site could not be reached:', 'gt3pg')); ?> + ' ' + error.message;
					});
				});
			})();
		</script>
		<?php
	}
}
