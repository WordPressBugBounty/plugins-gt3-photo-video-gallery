<?php

namespace GT3\PhotoVideoGallery;
if(!defined('ABSPATH')) {
	exit;
} // Exit if accessed directly

require_once(GT3PG_PLUGINPATH."config.php");
require_once(GT3PG_PLUGINPATH."core/class/load.php");
require_once(GT3PG_PLUGINPATH."core/pg-functions.php");
require_once(GT3PG_PLUGINPATH."core/actions.php");
require_once(__DIR__.'/gutenberg_support.php');
require_once(__DIR__.'/rest_api.php');

require_once __DIR__.'/autoload.php';

Settings::instance();
Assets::instance();
Elementor\Core::instance();
Usage::instance();
Abilities::instance();
OAuth::instance();
if(is_admin()) {
	AI_Admin::instance();
}

if (!defined('GT3PG_PRO_FILE')) {
	require_once __DIR__.'/cpt/gallery/init.php';
}

