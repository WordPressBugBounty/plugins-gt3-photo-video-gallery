<?php

namespace GT3\PhotoVideoGallery\Elementor\Atomic;

defined('ABSPATH') OR exit;

use Elementor\Modules\AtomicWidgets\Controls\Base\Atomic_Control_Base;

class Images_Control extends Atomic_Control_Base {
	const TYPE = 'gt3-gallery-images';

	public function get_type(): string {
		return self::TYPE;
	}

	public function get_props(): array {
		return array(
			'i18n' => array(
				'add'          => esc_html__('Add images', 'gt3pg_pro'),
				'addButton'    => esc_html__('Add to gallery', 'gt3pg_pro'),
				'edit'         => esc_html__('Edit gallery', 'gt3pg_pro'),
				'editImage'    => esc_html__('Edit image', 'gt3pg_pro'),
				'clear'        => esc_html__('Remove all images', 'gt3pg_pro'),
				'clearConfirm' => esc_html__('Remove all images from this gallery?', 'gt3pg_pro'),
				'remove'       => esc_html__('Remove image', 'gt3pg_pro'),
				'empty'      => esc_html__('No images selected', 'gt3pg_pro'),
				'frameTitle' => esc_html__('Gallery images', 'gt3pg_pro'),
				'selected'   => esc_html__('Images: %d', 'gt3pg_pro'),
			),
		);
	}
}
