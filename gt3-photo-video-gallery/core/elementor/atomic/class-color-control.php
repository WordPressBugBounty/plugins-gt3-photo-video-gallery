<?php

namespace GT3\PhotoVideoGallery\Elementor\Atomic;

defined('ABSPATH') OR exit;

use Elementor\Modules\AtomicWidgets\Controls\Base\Atomic_Control_Base;

class Color_Control extends Atomic_Control_Base {
	const TYPE = 'gt3-color';

	public function get_type(): string {
		return self::TYPE;
	}

	public function get_props(): array {
		return array();
	}
}
