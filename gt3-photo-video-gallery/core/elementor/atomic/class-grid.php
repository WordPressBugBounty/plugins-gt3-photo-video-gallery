<?php

namespace GT3\PhotoVideoGallery\Elementor\Atomic;

defined('ABSPATH') OR exit;

class Grid extends Base {
	public static function get_element_type(): string {
		return 'gt3-atomic-grid';
	}

	protected static function get_gallery_type(){
		return 'grid';
	}

	public function get_title(){
		return esc_html__('GT3 Grid', 'gt3pg_pro');
	}

	public function get_icon(){
		return 'eicon-gallery-grid';
	}

	protected static function get_settings_map(){
		return array_merge(
			array(
				'gridType' => array( self::ENUM, array( 'default', 'square', 'rectangle', 'rectangle-16x9', 'circle' ) ),
			),
			parent::get_settings_map()
		);
	}

	protected static function get_setting_dependency($key, array $setting){
		if('cornersType' === $key) {
			return self::dependency('gridType', 'circle', 'ne');
		}

		return parent::get_setting_dependency($key, $setting);
	}

	protected function get_settings_controls(){
		return array_merge(
			array(
				$this->select('gridType', esc_html__('Grid Type', 'gt3pg_pro'), array(
					'default'        => esc_html__('Default', 'gt3pg_pro'),
					'square'         => esc_html__('Square', 'gt3pg_pro'),
					'rectangle'      => esc_html__('Rectangle 4x3', 'gt3pg_pro'),
					'rectangle-16x9' => esc_html__('Rectangle 16x9', 'gt3pg_pro'),
					'circle'         => esc_html__('Circle', 'gt3pg_pro'),
				)),
			),
			parent::get_settings_controls()
		);
	}
}
