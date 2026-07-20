<?php
if (!defined('DOKU_INC')) die();

class admin_plugin_visitorstats extends DokuWiki_Admin_Plugin
{
    public function forAdminOnly()
    {
        return true;
    }

    public function getMenuSort()
    {
        return 190;
    }

    public function handle()
    {
        // no-op
    }

    public function html()
    {
        global $INPUT;

        ptln('<h1>' . hsc((string)$this->getLang('dashboard_title')) . '</h1>');

        /** @var syntax_plugin_visitorstats|null $syntax */
        $syntax = plugin_load('syntax', 'visitorstats');
        if ($syntax === null) {
            ptln('<p>' . hsc((string)$this->getLang('plugin_unavailable')) . '</p>');
            return;
        }

        $window = (string)$INPUT->str('vs_window');
        $orderby = (string)$INPUT->str('vs_orderby');
        $limit = (int)$INPUT->int('vs_limit');

        ptln($syntax->renderAdminDashboard([
            'window' => $window,
            'orderby' => $orderby,
            'limit' => $limit,
        ]));
    }
}
