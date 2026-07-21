<?php

/**
 *Configuration par défaut du plugin
 */
$meta['cookie_lifetime'] = array('string', '_pattern' => '/^\d+$/');
$meta['incoming_links'] = array('multiline');
$meta['ignore_incoming_links'] = array('string');
$meta['special_groups'] = array('multiline');
$meta['users_to_ignore'] = array('string');
$meta['ignore_admins'] = array('onoff');
$meta['ignore_namespaces'] = array('string', '_pattern' => '/^($|\/.*\/.*$)/');
$meta['max_log_window'] = array('multichoice', '_choices' => array('1d', '7d', '30d', '90d', '6m', '1y', 'thisyear', 'all'));
$meta['auto_purge_logs'] = array('onoff');
$meta['show_in_editor_menu'] = array('onoff');
