<?php

namespace GT3\PhotoVideoGallery\Elementor\Atomic;

defined('ABSPATH') OR exit;

class Masonry extends Base {
	public static function get_element_type(): string {
		return 'gt3-atomic-masonry';
	}

	protected static function get_gallery_type(){
		return 'masonry';
	}

	public function get_title(){
		return esc_html__('GT3 Masonry', 'gt3pg_pro');
	}

	public function get_icon(){
		return 'eicon-gallery-masonry';
	}
}
