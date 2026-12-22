<?php

namespace GT3\PhotoVideoGallery\Elementor\Atomic;

defined('ABSPATH') OR exit;

use Elementor\Modules\AtomicWidgets\Controls\Section;
use Elementor\Modules\AtomicWidgets\Controls\Types\Number_Control;
use Elementor\Modules\AtomicWidgets\Controls\Types\Select_Control;
use Elementor\Modules\AtomicWidgets\Controls\Types\Text_Control;
use Elementor\Modules\AtomicWidgets\DynamicTags\Dynamic_Prop_Type;
use Elementor\Modules\AtomicWidgets\Elements\Base\Atomic_Widget_Base;
use Elementor\Modules\AtomicWidgets\Elements\Base\Has_Template;
use Elementor\Modules\AtomicWidgets\Elements\TemplateRenderer\Template_Renderer;
use Elementor\Modules\AtomicWidgets\PropTypes\Attributes_Prop_Type;
use Elementor\Modules\AtomicWidgets\PropTypes\Classes_Prop_Type;
use Elementor\Modules\AtomicWidgets\PropTypes\Color_Prop_Type;
use Elementor\Modules\AtomicWidgets\PropTypes\Primitives\Number_Prop_Type;
use Elementor\Modules\AtomicWidgets\PropTypes\Primitives\String_Prop_Type;
use Elementor\Modules\AtomicWidgets\PropDependencies\Manager as Dependency_Manager;
use Elementor\Modules\AtomicWidgets\Styles\Style_Definition;
use Elementor\Modules\AtomicWidgets\Styles\Style_Variant;
use Elementor\Modules\Components\PropTypes\Overridable_Prop_Type;
use Elementor\Plugin;
use Elementor\Utils;
use Elementor\Widgets_Manager;
use WP_REST_Request;
use WP_REST_Server;

abstract class Base extends Atomic_Widget_Base {
	use Has_Template;

	const SCRIPT_HANDLE = 'gt3pg-lite-elementor-atomic-gallery';
	const CONTROL_SCRIPT_HANDLE = 'gt3pg-lite-elementor-atomic-gallery-editor';
	const REST_NAMESPACE = 'gt3/v1';
	const REST_ROUTE = '/elementor/atomic-gallery';

	const ENUM = 'enum';
	const INT = 'int';
	const COLOR = 'color';

	abstract protected static function get_gallery_type();

	public static function get_widgets(){
		return array(
			'grid'    => Grid::class,
			'masonry' => Masonry::class,
		);
	}

	public static function bootstrap(){
		add_action('elementor/widgets/register', function(Widgets_Manager $widgets_manager){
			foreach(self::get_widgets() as $class) {
				$widgets_manager->register(new $class());
			}
		});
		add_action('rest_api_init', array( __CLASS__, 'register_rest_route' ));
		add_action('elementor/editor/after_enqueue_scripts', array( __CLASS__, 'enqueue_editor_scripts' ));
	}

	public function get_keywords(){
		return array( 'gt3', 'gallery', 'photo', 'image', static::get_gallery_type() );
	}

	protected static function get_settings_map(){
		$bool = array( 'default', '1', '0' );

		return array(
			'linkTo'        => array( self::ENUM, array( 'default', 'post', 'file', 'lightbox', 'none' ) ),
			'showTitle'     => array( self::ENUM, $bool ),
			'showCaption'   => array( self::ENUM, $bool ),
			'imageSize'     => array( self::ENUM, array( 'default', 'medium', 'medium_large', 'large', 'gt3pg_optimized', 'full' ) ),
			'columns'       => array( self::ENUM, array( 'default', '1', '2', '3', '4', '5', '6', '7', '8', '9' ) ),
			'random'        => array( self::ENUM, $bool ),
			'isMargin'      => array( self::ENUM, array( 'default', 'custom' ) ),
			'margin'        => array( self::INT, 20, array( 'isMargin', 'custom' ) ),
			'cornersType'   => array( self::ENUM, array( 'default', 'standard', 'rounded' ) ),
			'borderType'    => array( self::ENUM, $bool ),
			'borderSize'    => array( self::INT, 1, array( 'borderType', '1' ) ),
			'borderPadding' => array( self::INT, 1, array( 'borderType', '1' ) ),
			'borderColor'   => array( self::COLOR, '', array( 'borderType', '1' ) ),
		);
	}

	public static function get_setting_keys(){
		return array_merge(array( 'source', 'images', 'gallery' ), array_keys(static::get_settings_map()));
	}

	protected static function define_props_schema(): array {
		$schema = array(
			'classes' => Classes_Prop_Type::make()->default(array()),
			'source'  => String_Prop_Type::make()
				->enum(array( 'images', 'gallery' ))
				->default('images')
				->meta(Dynamic_Prop_Type::ignore()),
			'images'  => String_Prop_Type::make()
				->default('')
				->meta(Dynamic_Prop_Type::ignore())
				->set_dependencies(self::dependency('source', 'images')),
			'gallery' => String_Prop_Type::make()
				->default('')
				->meta(Dynamic_Prop_Type::ignore())
				->set_dependencies(self::dependency('source', 'gallery')),
		);

		foreach(static::get_settings_map() as $key => $setting) {
			switch($setting[0]) {
				case self::INT:
					$prop = Number_Prop_Type::make()->default($setting[1]);
					break;
				case self::COLOR:
					$prop = Color_Prop_Type::make();
					break;
				default:
					$prop = String_Prop_Type::make()->enum($setting[1])->default('default');
			}
			$prop->meta(Dynamic_Prop_Type::ignore());

			$dependency = static::get_setting_dependency($key, $setting);
			if($dependency) {
				$prop->set_dependencies($dependency);
			}

			$schema[$key] = $prop;
		}

		$schema['attributes'] = Attributes_Prop_Type::make()->meta(Overridable_Prop_Type::ignore());

		return $schema;
	}

	protected static function get_setting_dependency($key, array $setting){
		return isset($setting[2]) ? self::dependency($setting[2][0], $setting[2][1]) : null;
	}

	protected static function dependency($path, $value, $operator = 'eq'){
		return Dependency_Manager::make()
			->where(array(
				'operator' => $operator,
				'path'     => array( $path ),
				'value'    => $value,
				'effect'   => 'hide',
			))
			->get();
	}

	protected function define_atomic_controls(): array {
		return array(
			Section::make()
				->set_label(esc_html__('Images', 'gt3pg_pro'))
				->set_id('content')
				->set_items(array(
					Select_Control::bind_to('source')
						->set_label(esc_html__('Source', 'gt3pg_pro'))
						->set_options(array(
							array( 'value' => 'images', 'label' => esc_html__('Select images', 'gt3pg_pro') ),
							array( 'value' => 'gallery', 'label' => esc_html__('GT3 Gallery', 'gt3pg_pro') ),
						)),
					Images_Control::bind_to('images')
						->set_label(esc_html__('Images', 'gt3pg_pro')),
					Select_Control::bind_to('gallery')
						->set_label(esc_html__('Gallery', 'gt3pg_pro'))
						->set_placeholder(esc_html__('Select a gallery', 'gt3pg_pro'))
						->set_options($this->get_gallery_options()),
				)),
			Section::make()
				->set_label(esc_html__('Settings', 'gt3pg_pro'))
				->set_id('settings')
				->set_items(array_merge(
					$this->get_settings_controls(),
					array(
						Text_Control::bind_to('_cssid')
							->set_label(esc_html__('ID', 'gt3pg_pro')),
					)
				)),
		);
	}

	protected function get_settings_controls(){
		$bool = array(
			'default' => esc_html__('Default', 'gt3pg_pro'),
			'1'       => esc_html__('Enabled', 'gt3pg_pro'),
			'0'       => esc_html__('Disabled', 'gt3pg_pro'),
		);

		$columns = array( 'default' => esc_html__('Default', 'gt3pg_pro') );
		foreach(range(1, 9) as $column) {
			$columns[(string) $column] = (string) $column;
		}

		return array(
			$this->select('linkTo', esc_html__('Link Image To', 'gt3pg_pro'), array(
				'default'  => esc_html__('Default', 'gt3pg_pro'),
				'post'     => esc_html__('Attachment Page', 'gt3pg_pro'),
				'file'     => esc_html__('File', 'gt3pg_pro'),
				'lightbox' => esc_html__('Lightbox', 'gt3pg_pro'),
				'none'     => esc_html__('None', 'gt3pg_pro'),
			)),
			$this->select('showTitle', esc_html__('Show Image Title', 'gt3pg_pro'), $bool),
			$this->select('showCaption', esc_html__('Show Captions', 'gt3pg_pro'), $bool),
			$this->select('imageSize', esc_html__('Select Image Size', 'gt3pg_pro'), array(
				'default'         => esc_html__('Default', 'gt3pg_pro'),
				'medium'          => esc_html__('Medium (300px)', 'gt3pg_pro'),
				'medium_large'    => esc_html__('Thumbnail (768px)', 'gt3pg_pro'),
				'large'           => esc_html__('Large (1024px)', 'gt3pg_pro'),
				'gt3pg_optimized' => esc_html__('Optimized', 'gt3pg_pro'),
				'full'            => esc_html__('Full Size', 'gt3pg_pro'),
			)),
			$this->select('columns', esc_html__('Columns', 'gt3pg_pro'), $columns),
			$this->select('random', esc_html__('Random Order', 'gt3pg_pro'), $bool),
			$this->select('isMargin', esc_html__('Margin', 'gt3pg_pro'), array(
				'default' => esc_html__('Default', 'gt3pg_pro'),
				'custom'  => esc_html__('Custom', 'gt3pg_pro'),
			)),
			$this->number('margin', esc_html__('Margin, px', 'gt3pg_pro')),
			$this->select('cornersType', esc_html__('Corners Type', 'gt3pg_pro'), array(
				'default'  => esc_html__('Default', 'gt3pg_pro'),
				'standard' => esc_html__('Standard', 'gt3pg_pro'),
				'rounded'  => esc_html__('Rounded', 'gt3pg_pro'),
			)),
			$this->select('borderType', esc_html__('Image Border', 'gt3pg_pro'), $bool),
			$this->number('borderSize', esc_html__('Border Size, px', 'gt3pg_pro')),
			$this->number('borderPadding', esc_html__('Border Padding, px', 'gt3pg_pro')),
			Color_Control::bind_to('borderColor')
				->set_label(esc_html__('Border Color', 'gt3pg_pro')),
		);
	}

	protected function select($key, $label, array $options){
		$items = array();
		foreach($options as $value => $option_label) {
			$items[] = array( 'value' => (string) $value, 'label' => $option_label );
		}

		return Select_Control::bind_to($key)
			->set_label($label)
			->set_options($items);
	}

	protected function number($key, $label){
		return Number_Control::bind_to($key)
			->set_label($label)
			->set_min(0)
			->set_should_force_int(true);
	}

	protected function define_base_styles(): array {
		return array(
			'base' => Style_Definition::make()
				->add_variant(
					Style_Variant::make()
						->add_prop('display', String_Prop_Type::generate('block'))
				),
		);
	}

	private function get_gallery_options(){
		$options = array();
		foreach(\GT3_Post_Type_Gallery::get_galleries() as $id => $title) {
			$options[] = array( 'value' => (string) $id, 'label' => $title );
		}

		return $options;
	}

	protected function get_templates(): array {
		return array(
			'gt3pg/elements/gallery' => __DIR__.'/gallery.html.twig',
		);
	}

	protected function get_template_extra_context(): array {
		return array(
			'setting_keys' => static::get_setting_keys(),
			'i18n'         => array(
				'empty'   => esc_html__('Add images or select a gallery in the panel', 'gt3pg_pro'),
				'loading' => esc_html__('Loading gallery…', 'gt3pg_pro'),
			),
		);
	}

	protected function render(){
		try {
			$renderer = Template_Renderer::instance();

			foreach(array_merge($this->get_shared_templates(), $this->get_templates()) as $name => $path) {
				if(!$renderer->is_registered($name)) {
					$renderer->register($name, $path);
				}
			}

			$settings = $this->get_atomic_settings();

			echo $renderer->render($this->get_main_template(), array_merge($this->get_template_extra_context(), array(
				'id'             => $this->get_id(),
				'interaction_id' => $this->get_interaction_id(),
				'type'           => $this->get_name(),
				'settings'       => $settings,
				'base_styles'    => $this->get_base_styles_dictionary(),
				'content'        => static::render_gallery($settings),
			)));
		} catch(\Exception $e) {
			if(Utils::is_elementor_debug()) {
				throw $e;
			}
		}
	}

	public static function parse_image_ids($images){
		if(!is_string($images) || '' === $images) {
			return array();
		}

		$ids = array_filter(array_map('absint', explode(',', $images)));

		return array_values(array_unique(array_filter($ids, 'wp_attachment_is_image')));
	}

	public static function sanitize_settings(array $settings){
		$clean = array();

		foreach(static::get_settings_map() as $key => $setting) {
			if(isset($setting[2])) {
				list($parent, $expected) = $setting[2];
				if(!isset($settings[$parent]) || (string) $settings[$parent] !== $expected) {
					continue;
				}
			}

			$value = isset($settings[$key]) ? $settings[$key] : null;

			switch($setting[0]) {
				case self::INT:
					if(is_numeric($value)) {
						$clean[$key] = min(1000, max(0, (int) $value));
					}
					break;
				case self::COLOR:
					$color = is_string($value) ? self::sanitize_color($value) : '';
					if('' !== $color) {
						$clean[$key] = $color;
					}
					break;
				default:
					$value = is_scalar($value) ? (string) $value : '';
					if('default' !== $value && in_array($value, $setting[1], true)) {
						$clean[$key] = $value;
					}
			}
		}

		return $clean;
	}

	private static function sanitize_color($color){
		$color = trim($color);
		if(preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $color)) {
			return $color;
		}
		if(preg_match('/^(rgba?|hsla?)\(\s*[0-9.%,\s\/]+\)$/i', $color)) {
			return $color;
		}

		return '';
	}

	public static function render_gallery(array $settings, $check_access = false){
		$source = isset($settings['source']) && 'gallery' === $settings['source'] ? 'gallery' : 'images';

		if('gallery' === $source) {
			$id = isset($settings['gallery']) ? absint($settings['gallery']) : 0;
			if(!$id || !\GT3_Post_Type_Gallery::can_view_gallery($id)) {
				return '';
			}
			$ids = \GT3_Post_Type_Gallery::get_gallery_images($id);
		} else {
			$id  = 0;
			$ids = self::parse_image_ids(isset($settings['images']) ? $settings['images'] : '');
			if($check_access) {
				$ids = array_values(array_filter($ids, function($image_id){
					return current_user_can('read_post', $image_id);
				}));
			}
		}

		if(empty($ids)) {
			return '';
		}

		return \GT3_Post_Type_Gallery::instance()->render_gallery(array_merge(
			static::sanitize_settings($settings),
			array(
				'id'   => $id,
				'type' => static::get_gallery_type(),
				'ids'  => $ids,
			)
		));
	}

	public function get_script_depends(){
		return array_merge(parent::get_script_depends(), array( self::SCRIPT_HANDLE ));
	}

	public function register_frontend_handlers(){
		if(wp_script_is(self::SCRIPT_HANDLE, 'registered')) {
			return;
		}

		wp_register_script(
			self::SCRIPT_HANDLE,
			GT3PG_LITE_JS_URL.'elementor/atomic-gallery.js',
			array( 'elementor-v2-frontend-handlers' ),
			filemtime(GT3PG_LITE_JS_PATH.'elementor/atomic-gallery.js'),
			true
		);

		if(Plugin::$instance->preview && Plugin::$instance->preview->is_preview_mode()) {
			wp_add_inline_script(
				self::SCRIPT_HANDLE,
				'window.gt3pgAtomicGallery = '.wp_json_encode(array(
					'restUrl' => rest_url(self::REST_NAMESPACE.self::REST_ROUTE),
					'nonce'   => wp_create_nonce('wp_rest'),
				)).';',
				'before'
			);
		}
	}

	public static function register_rest_route(){
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => function(){
						return current_user_can('edit_posts');
					},
					'callback'            => array( __CLASS__, 'rest_render' ),
					'args'                => array(
						'widget'   => array(
							'type'     => 'string',
							'enum'     => array_keys(self::get_widgets()),
							'required' => true,
						),
						'settings' => array(
							'type'    => 'object',
							'default' => array(),
						),
					),
				),
			)
		);
	}

	public static function rest_render(WP_REST_Request $request){
		$widgets  = self::get_widgets();
		$class    = $widgets[$request->get_param('widget')];
		$settings = $request->get_param('settings');

		return rest_ensure_response(array(
			'rendered' => $class::render_gallery(is_array($settings) ? $settings : array(), true),
		));
	}

	public static function enqueue_editor_scripts(){
		wp_enqueue_media();
		wp_enqueue_script(
			self::CONTROL_SCRIPT_HANDLE,
			GT3PG_LITE_JS_URL.'elementor/atomic-gallery-editor.js',
			array(
				'react',
				'wp-i18n',
				'media-editor',
				'media-grid',
				'elementor-v2-editor-editing-panel',
				'elementor-v2-editor-controls',
				'elementor-v2-editor-props',
				'elementor-v2-ui',
				'elementor-v2-icons',
			),
			filemtime(GT3PG_LITE_JS_PATH.'elementor/atomic-gallery-editor.js'),
			true
		);
	}
}
