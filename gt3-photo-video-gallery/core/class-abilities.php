<?php

namespace GT3\PhotoVideoGallery;

use WP_Error;
use WP_Query;

defined('ABSPATH') OR exit;

class Abilities {
	const CATEGORY       = 'gt3-gallery';
	const OPTION         = 'gt3pg_ai_enabled';
	const MAX_IMAGE_SIZE = 400000;
	const SERVER_ID      = 'gt3-gallery';
	const PRO_URL        = 'https://gt3themes.com/gt3-photo-and-video-gallery-pro/';
	const NO_ITEMS       = array( 'albums', 'instagram' );
	const ELEMENTOR_KEYS = array( 'columnsTablet' => 'columns_tablet', 'columnsMobile' => 'columns_mobile' );
	const LOCKED_KEYS    = array( 'firstLoad', 'align', 'blockAlignment', 'textAlignment', '_uid', '_blockName', 'className', 'blockAnimation', 'source', 'gallery', 'ids', 'collection', 'categories', 'customOrder', 'images', 'lock', 'metadata', 'style' );

	private static $instance = null;

	/** @return self */
	public static function instance(){
		if(is_null(static::$instance)) {
			static::$instance = new static();
		}

		return static::$instance;
	}

	private function __construct(){
		if(!function_exists('wp_register_ability')) {
			return;
		}

		add_action('wp_abilities_api_categories_init', array( $this, 'register_category' ));
		add_action('wp_abilities_api_init', array( $this, 'register_abilities' ));
		add_action('mcp_adapter_init', array( $this, 'register_mcp_server' ));
	}

	public static function pro_active(){
		return defined('GT3PG_PRO_FILE');
	}

	public static function is_enabled(){
		return (bool) apply_filters('gt3pg/ai/enabled', '1' === get_option(self::OPTION));
	}

	public static function tool_names(){
		return array(
			self::CATEGORY.'/list-galleries',
			self::CATEGORY.'/get-gallery',
			self::CATEGORY.'/get-image',
			self::CATEGORY.'/find-page-galleries',
		);
	}

	public function register_mcp_server($adapter){
		if(self::pro_active() || !self::is_enabled() || !is_object($adapter) || !method_exists($adapter, 'create_server') || !class_exists('WP\\MCP\\Transport\\HttpTransport')) {
			return;
		}

		$adapter->create_server(
			self::SERVER_ID,
			self::SERVER_ID,
			'mcp',
			__('GT3 Gallery', 'gt3pg'),
			__('Read galleries created with GT3 Photo & Video Gallery, both those kept in GT3 Galleries and those placed on pages and posts as blocks or Elementor widgets: their items, pictures, titles, alt text and captions. Editing alt text and captions, building and reordering galleries and changing layouts is available in GT3 Photo & Video Gallery Pro.', 'gt3pg'),
			defined('GT3PG_PLUGIN_VERSION') ? GT3PG_PLUGIN_VERSION : '1.0.0',
			array( 'WP\\MCP\\Transport\\HttpTransport' ),
			class_exists('WP\\MCP\\Infrastructure\\ErrorHandling\\ErrorLogMcpErrorHandler') ? 'WP\\MCP\\Infrastructure\\ErrorHandling\\ErrorLogMcpErrorHandler' : null,
			null,
			self::tool_names()
		);
	}

	public function register_category(){
		if(self::pro_active() || !self::is_enabled()) {
			return;
		}
		wp_register_ability_category(self::CATEGORY, array(
			'label'       => __('GT3 Photo & Video Gallery', 'gt3pg'),
			'description' => __('Read galleries, their images and videos created with GT3 Photo & Video Gallery.', 'gt3pg'),
		));
	}

	private function meta(){
		return array(
			'public'       => true,
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		);
	}

	public function register_abilities(){
		if(self::pro_active() || !self::is_enabled()) {
			return;
		}
		wp_register_ability(self::CATEGORY.'/list-galleries', array(
			'label'               => __('List galleries', 'gt3pg'),
			'description'         => __('Lists GT3 galleries the current user can see: id, title, status, layout type and number of items. Use get-gallery for the items of one gallery.', 'gt3pg'),
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'search'   => array( 'type' => 'string', 'description' => __('Search in gallery titles.', 'gt3pg') ),
					'page'     => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
					'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'total'     => array( 'type' => 'integer' ),
					'galleries' => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => array( $this, 'list_galleries' ),
			'permission_callback' => array( $this, 'can_read' ),
			'meta'                => $this->meta(),
		));
		wp_register_ability(self::CATEGORY.'/get-gallery', array(
			'label'               => __('Get gallery', 'gt3pg'),
			'description'         => __('Returns one gallery with its items in display order: attachment id, kind (image or video), title, alt text, caption, description, size and video link. Use get-image to look at a picture. This connection is read-only: saving alt text or captions, reordering items and changing layouts need GT3 Photo & Video Gallery Pro.', 'gt3pg'),
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => __('Gallery id.', 'gt3pg') ),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( $this, 'get_gallery' ),
			'permission_callback' => array( $this, 'can_read_gallery' ),
			'meta'                => $this->meta(),
		));
		wp_register_ability(self::CATEGORY.'/get-image', array(
			'label'               => __('Get gallery image', 'gt3pg'),
			'description'         => __('Returns a picture (medium size) so it can be looked at, for example to write alt text or pick the best shots. Give a gallery id and the 0-based position from get-gallery, or an attachment_id from find-page-galleries. For a video its poster image is returned when one exists.', 'gt3pg'),
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id'       => array( 'type' => 'integer', 'minimum' => 1, 'description' => __('Gallery id.', 'gt3pg') ),
					'position'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => __('0-based position of the item in the gallery.', 'gt3pg') ),
					'attachment_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => __('Media library attachment id, instead of id and position.', 'gt3pg') ),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( $this, 'get_image' ),
			'permission_callback' => array( $this, 'can_get_image' ),
			'meta'                => array_merge($this->meta(), array( 'show_in_rest' => false )),
		));
		wp_register_ability(self::CATEGORY.'/find-page-galleries', array(
			'label'               => __('Find galleries on pages', 'gt3pg'),
			'description'         => __('Finds GT3 galleries placed directly on pages and posts, as blocks or Elementor widgets. Give the address of a page (url) or its post_id to get every gallery on it: the editor (blocks or elementor), the layout type, where the items come from, the items and the settings set on it. Give neither to list the pages that contain GT3 galleries. Galleries kept in GT3 Galleries are read with get-gallery instead. This connection is read-only: changing the items, layout or settings of a gallery on a page needs GT3 Photo & Video Gallery Pro.', 'gt3pg'),
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'url'     => array( 'type' => 'string', 'description' => __('Address of a page or post on this site.', 'gt3pg') ),
					'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'search'  => array( 'type' => 'string', 'description' => __('When listing pages: words in the page title.', 'gt3pg') ),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( $this, 'find_page_galleries' ),
			'permission_callback' => array( $this, 'can_read_page' ),
			'meta'                => $this->meta(),
		));
	}

	public function can_read(){
		return current_user_can('edit_posts');
	}

	public function can_read_gallery($input = array()){
		if(!current_user_can('edit_posts')) {
			return false;
		}
		$id = is_array($input) && isset($input['id']) ? absint($input['id']) : 0;

		return $id && \GT3_Post_Type_Gallery::can_view_gallery($id);
	}

	public function list_galleries($input = array()){
		$input    = is_array($input) ? $input : array();
		$per_page = isset($input['per_page']) ? max(1, min(50, absint($input['per_page']))) : 20;
		$page     = isset($input['page']) ? max(1, absint($input['page'])) : 1;

		$query = new WP_Query(array(
			'post_type'      => \GT3_Post_Type_Gallery::post_type,
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => $per_page,
			'paged'          => $page,
			's'              => isset($input['search']) ? sanitize_text_field($input['search']) : '',
			'perm'           => 'readable',
			'no_found_rows'  => false,
		));

		$galleries = array();
		foreach($query->posts as $gallery_post) {
			if(!\GT3_Post_Type_Gallery::can_view_gallery($gallery_post->ID)) {
				continue;
			}
			$galleries[] = array(
				'id'         => $gallery_post->ID,
				'title'      => get_the_title($gallery_post),
				'status'     => $gallery_post->post_status,
				'protected'  => '' !== $gallery_post->post_password,
				'type'       => $this->gallery_type($gallery_post->ID),
				'item_count' => count(\GT3_Post_Type_Gallery::get_gallery_images($gallery_post->ID)),
				'modified'   => get_post_modified_time('c', true, $gallery_post),
				'link'       => get_permalink($gallery_post),
			);
		}

		return array(
			'total'     => (int) $query->found_posts,
			'page'      => $page,
			'per_page'  => $per_page,
			'galleries' => $galleries,
		);
	}

	public function get_gallery($input = array()){
		$id           = absint($input['id']);
		$gallery_post = get_post($id);
		if(!$gallery_post) {
			return new WP_Error('gt3pg_gallery_not_found', __('Gallery not found.', 'gt3pg'));
		}

		$items = array();
		foreach($this->gallery_items($id) as $position => $item) {
			$items[] = $this->describe_item($item, $position);
		}

		return array(
			'id'        => $id,
			'title'     => get_the_title($gallery_post),
			'status'    => $gallery_post->post_status,
			'protected' => '' !== $gallery_post->post_password,
			'type'      => $this->gallery_type($id),
			'link'      => get_permalink($gallery_post),
			'items'     => array_values(array_filter($items)),
			'editing'   => sprintf(
				__('Read-only. Saving alt text and captions, adding, removing or reordering items and changing the layout need GT3 Photo & Video Gallery Pro: %s', 'gt3pg'),
				self::PRO_URL
			),
		);
	}

	public function get_image($input = array()){
		if(!empty($input['attachment_id'])) {
			return $this->image_result(absint($input['attachment_id']));
		}
		if(!isset($input['id'], $input['position'])) {
			return new WP_Error('gt3pg_missing_position', __('Give a gallery id and position, or an attachment_id.', 'gt3pg'));
		}
		$position = absint($input['position']);
		$items    = $this->gallery_items(absint($input['id']));
		if(!key_exists($position, $items)) {
			return new WP_Error('gt3pg_item_not_found', __('There is no item at this position.', 'gt3pg'));
		}

		return $this->image_result($this->item_id($items[$position]));
	}

	private function image_result($attachment_id){
		$image_id = wp_attachment_is('video', $attachment_id) ? (int) get_post_thumbnail_id($attachment_id) : $attachment_id;
		$file     = $image_id ? $this->image_file($image_id) : '';
		if('' === $file) {
			return new WP_Error('gt3pg_no_image', __('This item has no viewable image file.', 'gt3pg'));
		}
		$size = filesize($file);
		if(!$size || $size > self::MAX_IMAGE_SIZE) {
			return new WP_Error('gt3pg_image_too_large', __('The image file is too large to return.', 'gt3pg'));
		}
		$type = wp_check_filetype($file);

		return array(
			'type'     => 'image',
			'results'  => file_get_contents($file),
			'mimeType' => $type['type'] ? $type['type'] : 'image/jpeg',
		);
	}

	public function can_get_image($input = array()){
		if(is_array($input) && !empty($input['attachment_id'])) {
			$id = absint($input['attachment_id']);

			return $this->can_read() && 'attachment' === get_post_type($id) && current_user_can('read_post', $id);
		}

		return $this->can_read_gallery($input);
	}

	public function can_read_page($input = array()){
		if(!$this->can_read()) {
			return false;
		}
		$id = $this->resolve_page(is_array($input) ? $input : array());

		return !is_int($id) || 0 === $id || current_user_can('edit_post', $id);
	}

	public function find_page_galleries($input = array()){
		$input = is_array($input) ? $input : array();
		$id    = $this->resolve_page($input);
		if(is_wp_error($id)) {
			return $id;
		}
		if(!$id) {
			return $this->list_pages(isset($input['search']) ? sanitize_text_field($input['search']) : '');
		}
		$post = get_post($id);

		$galleries = array();
		foreach($this->placements($id) as $placement) {
			$galleries[] = $this->describe_placement($placement);
		}
		$builder = $this->editor_of($post);
		$result  = array(
			'post_id'   => $id,
			'title'     => $this->page_title($id),
			'post_type' => $post->post_type,
			'status'    => $post->post_status,
			'link'      => get_permalink($post),
			'editor'    => $builder,
			'galleries' => $galleries,
		);
		$shortcodes = $this->shortcode_galleries($post->post_content);
		if($shortcodes) {
			$result['shortcodes'] = $shortcodes;
		}
		if('elementor' === $builder && !did_action('elementor/loaded')) {
			$result['note'] = __('This page is built with Elementor, but Elementor is not active, so the page does not show these galleries right now.', 'gt3pg');
		} elseif(!$galleries && !$shortcodes) {
			$result['note'] = __('No GT3 galleries were found on this page.', 'gt3pg');
		}
		$synced = $this->synced_patterns($post->post_content);
		if($synced) {
			$result['synced_patterns'] = $synced;
		}
		if($galleries) {
			$result['editing'] = sprintf(
				__('Read-only. Changing the items, layout type or settings of these galleries needs GT3 Photo & Video Gallery Pro: %s', 'gt3pg'),
				self::PRO_URL
			);
		}

		return $result;
	}

	private function page_title($id){
		$title = (string) get_post_field('post_title', $id);

		return '' === $title ? __('(no title)', 'gt3pg') : $title;
	}

	private function editor_of($post){
		if($this->uses_elementor($post->ID)) {
			return 'elementor';
		}

		return has_blocks($post->post_content) ? 'blocks' : 'classic';
	}

	private function synced_patterns($content){
		if(false === strpos((string) $content, '<!-- wp:block ')) {
			return array();
		}
		$found = array();
		$walk  = function($blocks) use (&$walk, &$found){
			foreach($blocks as $block) {
				if('core/block' === $block['blockName'] && !empty($block['attrs']['ref'])) {
					$ref = absint($block['attrs']['ref']);
					if($ref && !isset($found[$ref]) && current_user_can('edit_post', $ref) && false !== strpos((string) get_post_field('post_content', $ref), '<!-- wp:gt3pg-pro/')) {
						$found[$ref] = array(
							'post_id' => $ref,
							'title'   => $this->page_title($ref),
							'note'    => __('A synced pattern with GT3 galleries is used on this page. Read its galleries with this post_id.', 'gt3pg'),
						);
					}
				}
				if(!empty($block['innerBlocks'])) {
					$walk($block['innerBlocks']);
				}
			}
		};
		$walk(parse_blocks($content));

		return array_values($found);
	}

	private function is_page($id){
		$type = get_post_type($id);

		return $type && in_array($type, $this->page_types(), true);
	}

	private function page_types(){
		$types = get_post_types(array( 'show_ui' => true ));
		unset($types['attachment'], $types['wp_navigation'], $types['wp_template'], $types['wp_template_part'], $types[\GT3_Post_Type_Gallery::post_type]);

		return array_values($types);
	}

	private function resolve_page($input){
		if(!empty($input['post_id'])) {
			$id = absint($input['post_id']);
		} elseif(!empty($input['url']) && is_string($input['url'])) {
			$url = trim($input['url']);
			if(0 === strpos($url, '/') && 0 !== strpos($url, '//')) {
				$url = home_url($url);
			}
			$url  = esc_url_raw($url);
			$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
			$home = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
			if(!$host || $host !== $home) {
				return new WP_Error('gt3pg_other_site', __('This address is not on this site.', 'gt3pg'));
			}
			$url = preg_replace('#^(https?://)[^/?\#]+#i', '${1}'.$home.(wp_parse_url(home_url(), PHP_URL_PORT) ? ':'.wp_parse_url(home_url(), PHP_URL_PORT) : ''), $url);
			$id  = url_to_postid($url);
			if(!$id && '' === (string) wp_parse_url($url, PHP_URL_QUERY)
			   && untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH)) === untrailingslashit((string) wp_parse_url(home_url(), PHP_URL_PATH))
			   && 'page' === get_option('show_on_front')) {
				$id = (int) get_option('page_on_front');
			}
			if(!$id) {
				return new WP_Error('gt3pg_page_not_found', __('No single page or post was found at this address.', 'gt3pg'));
			}
		} else {
			return 0;
		}
		if(\GT3_Post_Type_Gallery::post_type === get_post_type($id)) {
			return new WP_Error('gt3pg_is_gallery', sprintf(__('This is GT3 gallery %d. Use get-gallery with this id.', 'gt3pg'), $id));
		}
		if(!$this->is_page($id)) {
			return new WP_Error('gt3pg_page_not_found', __('No page or post with this id.', 'gt3pg'));
		}
		if('trash' === get_post_status($id)) {
			return new WP_Error('gt3pg_page_trashed', __('This page is in the trash.', 'gt3pg'));
		}

		return $id;
	}

	private function list_pages($search){
		global $wpdb;
		$types  = $this->page_types();
		$sql    = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type IN (".implode(',', array_fill(0, count($types), '%s')).") AND p.post_status IN ('publish','draft','pending','private','future')"
		          ." AND (p.post_content LIKE %s OR p.post_content LIKE %s OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_elementor_data' AND m.meta_value LIKE %s))";
		$params = array_merge($types, array( '%'.$wpdb->esc_like('<!-- wp:gt3pg-pro/').'%', '%'.$wpdb->esc_like('[gt3-gallery').'%', '%'.$wpdb->esc_like('"widgetType":"gt3pg-').'%' ));
		if('' !== $search) {
			$sql     .= ' AND p.post_title LIKE %s';
			$params[] = '%'.$wpdb->esc_like($search).'%';
		}
		if(!current_user_can('edit_others_posts') && !current_user_can('edit_others_pages')) {
			$sql     .= ' AND p.post_author = %d';
			$params[] = get_current_user_id();
		}
		$sql .= ' ORDER BY p.post_modified DESC LIMIT 200';
		$ids  = $wpdb->get_col($wpdb->prepare($sql, $params));

		$pages = array();
		foreach($ids as $id) {
			$id = (int) $id;
			if(!current_user_can('edit_post', $id)) {
				continue;
			}
			$post  = get_post($id);
			$count = count($this->placements($id)) + count($this->shortcode_galleries($post->post_content));
			if(!$count) {
				continue;
			}
			$pages[] = array(
				'post_id'       => $id,
				'title'         => $this->page_title($id),
				'post_type'     => $post->post_type,
				'status'        => $post->post_status,
				'link'          => get_permalink($post),
				'editor'        => $this->editor_of($post),
				'gallery_count' => $count,
			);
			if(count($pages) >= 50) {
				break;
			}
		}

		return array( 'pages' => $pages );
	}

	private function uses_elementor($id){
		return 'builder' === get_post_meta($id, '_elementor_edit_mode', true);
	}

	private function collect_placements($tree, $editor, &$found, &$counter = 0){
		foreach($tree as $node) {
			if(!is_array($node)) {
				continue;
			}
			if('elementor' === $editor) {
				if(!is_array($counter)) {
					$counter = array();
				}
				if(isset($node['elType'], $node['widgetType']) && 'widget' === $node['elType'] && is_string($node['widgetType']) && 0 === strpos($node['widgetType'], 'gt3pg-')) {
					$key           = isset($node['id']) && is_scalar($node['id']) && '' !== (string) $node['id'] ? preg_replace('/[^A-Za-z0-9_]/', '', (string) $node['id']) : 'widget';
					$counter[$key] = isset($counter[$key]) ? $counter[$key] + 1 : 1;
					$found[]       = array(
						'ref'      => 'elementor-'.$key.($counter[$key] > 1 || 'widget' === $key ? '-'.$counter[$key] : ''),
						'type'     => substr($node['widgetType'], 6),
						'settings' => isset($node['settings']) && is_array($node['settings']) ? $node['settings'] : array(),
					);
				}
				if(!empty($node['elements']) && is_array($node['elements'])) {
					$this->collect_placements($node['elements'], $editor, $found, $counter);
				}
				continue;
			}
			if(isset($node['blockName']) && is_string($node['blockName']) && 0 === strpos($node['blockName'], 'gt3pg-pro/')) {
				$found[] = array(
					'ref'      => 'block-'.$counter,
					'type'     => substr($node['blockName'], 10),
					'settings' => isset($node['attrs']) && is_array($node['attrs']) ? $node['attrs'] : array(),
				);
				$counter++;
			}
			if(!empty($node['innerBlocks']) && is_array($node['innerBlocks'])) {
				$this->collect_placements($node['innerBlocks'], $editor, $found, $counter);
			}
		}
	}

	private function placements($id){
		$found = array();
		$post  = get_post($id);
		if($post && false !== strpos($post->post_content, '<!-- wp:gt3pg-pro/')) {
			$this->collect_placements(parse_blocks($post->post_content), 'blocks', $found);
		}
		if($this->uses_elementor($id)) {
			$raw  = get_post_meta($id, '_elementor_data', true);
			$data = is_array($raw) ? $raw : json_decode((string) $raw, true);
			if(is_array($data)) {
				$this->collect_placements($data, 'elementor', $found);
			}
		}

		return $found;
	}

	private function describe_placement($placement){
		$settings  = $placement['settings'];
		$elementor = 0 === strpos($placement['ref'], 'elementor-');
		$source    = isset($settings['source']) && '' !== $settings['source'] ? $settings['source'] : 'module';
		$result    = array(
			'ref'    => $placement['ref'],
			'editor' => $elementor ? 'elementor' : 'blocks',
			'type'   => $placement['type'],
		);
		if(in_array($placement['type'], self::NO_ITEMS, true)) {
			$result['holds_items'] = false;
			$source                = '';
		} else {
			$result['source'] = $source;
		}
		if('module' === $source) {
			$items = array();
			foreach($this->decode_items(isset($settings['ids']) ? $settings['ids'] : '') as $position => $item) {
				$items[] = $this->describe_item($item, $position);
			}
			$result['items'] = array_values(array_filter($items));
		} elseif('gallery' === $source) {
			$result['gallery_id'] = absint(isset($settings['gallery']) ? $settings['gallery'] : 0);
		} elseif('collection' === $source) {
			$result['collection'] = isset($settings['collection']) ? (string) $settings['collection'] : '';
		} elseif('categories' === $source) {
			$result['categories'] = isset($settings['categories']) ? array_values((array) $settings['categories']) : array();
		}

		$block = \WP_Block_Type_Registry::get_instance()->get_registered('gt3pg-pro/'.$placement['type']);
		$keys  = $block && is_array($block->attributes) ? array_keys(array_diff_key($block->attributes, array_flip(self::LOCKED_KEYS))) : array();
		$set   = array();
		foreach($keys as $key) {
			$stored = $elementor && isset(self::ELEMENTOR_KEYS[$key]) ? self::ELEMENTOR_KEYS[$key] : $key;
			$value  = key_exists($stored, $settings) ? $settings[$stored] : null;
			if(is_array($value) && isset($value['size']) && is_scalar($value['size']) && '' !== (string) $value['size']) {
				$value = (string) $value['size'];
			}
			if(is_scalar($value) && '' !== (string) $value && 'default' !== $value) {
				$set[$key] = $value;
			}
		}
		if(!empty($settings['_uid']) && is_scalar($settings['_uid'])) {
			$result['uid'] = (string) $settings['_uid'];
		}
		$result['settings'] = $set ? $set : new \stdClass();

		return $result;
	}

	private function decode_items($raw){
		$items = $raw;
		if(is_string($raw)) {
			$items = json_decode($raw, true);
			if(!is_array($items) && preg_match('/^[\d,\s]+$/', $raw)) {
				$items = array_filter(array_map('absint', explode(',', $raw)));
			}
		}

		return is_array($items) ? array_values($items) : array();
	}

	private function shortcode_galleries($content){
		if(false === strpos((string) $content, '[gt3-gallery')) {
			return array();
		}
		preg_match_all('/'.get_shortcode_regex(array( 'gt3-gallery' )).'/', $content, $matches, PREG_SET_ORDER);
		$found = array();
		foreach($matches as $match) {
			$atts    = shortcode_parse_atts($match[3]);
			$found[] = array(
				'shortcode'  => $match[0],
				'gallery_id' => is_array($atts) && isset($atts['id']) ? absint($atts['id']) : 0,
			);
		}

		return $found;
	}

	private function gallery_items($id){
		$items = \GT3_Post_Type_Gallery::get_gallery_images($id);

		return is_array($items) ? array_values($items) : array();
	}

	private function item_id($item){
		return is_array($item) ? (isset($item['id']) ? absint($item['id']) : 0) : absint($item);
	}

	private function gallery_type($id){
		$type = get_post_meta($id, '_cpt_gt3_gallery_type', true);

		return is_string($type) && '' !== $type ? $type : 'default';
	}

	private function describe_item($item, $position){
		$attachment_id = $this->item_id($item);
		$attachment    = $attachment_id ? wp_prepare_attachment_for_js($attachment_id) : null;
		if(!$attachment) {
			return null;
		}
		$snapshot = is_array($item) ? $item : array();
		$data     = array_merge($attachment, array_intersect_key($snapshot, array_flip(array( 'title', 'alt', 'caption', 'description' ))));

		$video = $this->video_link($attachment_id, $snapshot);

		return array(
			'position'      => $position,
			'attachment_id' => $attachment_id,
			'kind'          => ($video || 'video' === $attachment['type']) ? 'video' : 'image',
			'title'         => (string) $data['title'],
			'alt'           => (string) $data['alt'],
			'caption'       => (string) $data['caption'],
			'description'   => (string) $data['description'],
			'width'         => isset($attachment['width']) ? (int) $attachment['width'] : 0,
			'height'        => isset($attachment['height']) ? (int) $attachment['height'] : 0,
			'mime_type'     => (string) $attachment['mime'],
			'thumbnail_url' => $this->thumbnail_url($attachment_id),
			'video'         => $video,
		);
	}

	private function video_link($attachment_id, $snapshot){
		$link  = isset($snapshot['videoLink']) && is_array($snapshot['videoLink']) ? $snapshot['videoLink'] : array();
		$keys  = array( 'youtube' => 'youtube_url', 'vimeo' => 'vimeo_url', 'hosted' => 'hosted_url', 'external' => 'external_url' );
		$order = isset($link['video_type']) && isset($keys[$link['video_type']]) ? array( $link['video_type'] => $keys[$link['video_type']] ) : $keys;
		foreach($order as $type => $key) {
			if(empty($link[$key]) || !is_string($link[$key])) {
				continue;
			}
			$value = trim($link[$key]);
			if('youtube' === $type && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $value)) {
				$value = 'https://www.youtube.com/watch?v='.$value;
			} elseif('vimeo' === $type && ctype_digit($value)) {
				$value = 'https://vimeo.com/'.$value;
			}

			return array( 'type' => $type, 'url' => esc_url_raw($value) );
		}
		$global = get_post_meta($attachment_id, 'gt3_video_url', true);
		if(is_string($global) && '' !== trim($global)) {
			return array( 'type' => 'link', 'url' => esc_url_raw(trim($global)) );
		}

		return null;
	}

	private function thumbnail_url($attachment_id){
		$image_id = wp_attachment_is('video', $attachment_id) ? (int) get_post_thumbnail_id($attachment_id) : $attachment_id;
		$src      = $image_id ? wp_get_attachment_image_src($image_id, 'medium') : false;

		return $src ? $src[0] : '';
	}

	private function image_file($image_id){
		$original = get_attached_file($image_id);
		if(!$original || !wp_attachment_is_image($image_id)) {
			return '';
		}
		$medium = image_get_intermediate_size($image_id, 'medium');
		if($medium && !empty($medium['path'])) {
			$uploads = wp_get_upload_dir();
			$path    = path_join($uploads['basedir'], $medium['path']);
			if(is_readable($path)) {
				return $path;
			}
		}

		return is_readable($original) ? $original : '';
	}
}
