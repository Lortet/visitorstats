<?php

use dokuwiki\plugin\prosemirror\schema\Node;
use dokuwiki\plugin\visitorstats\parser\VisitorstatsNode;

class action_plugin_visitorstats_prosemirror extends \dokuwiki\Extension\ActionPlugin
{
    public function register(Doku_Event_Handler $controller)
    {
        $controller->register_hook('DOKUWIKI_STARTED', 'AFTER', $this, 'addJsInfo');
        $controller->register_hook('PROSEMIRROR_RENDER_PLUGIN', 'BEFORE', $this, 'handleRender');
        $controller->register_hook('PROSEMIRROR_PARSE_UNKNOWN', 'BEFORE', $this, 'handleParseUnknown');
    }

    public function addJsInfo(Doku_Event $event)
    {
        global $JSINFO;
        if (!isset($JSINFO['plugins'])) $JSINFO['plugins'] = [];
        if (!isset($JSINFO['plugins']['visitorstats'])) $JSINFO['plugins']['visitorstats'] = [];
        $JSINFO['plugins']['visitorstats']['show_in_editor_menu'] = (bool)$this->getConf('show_in_editor_menu');
    }

    public function handleRender(Doku_Event $event)
    {
        $data = $event->data;
        $name = (string)($data['name'] ?? '');
        if (
            $name !== 'visitorstatstop' &&
            $name !== 'plugin_visitorstats' &&
            substr($name, -15) !== 'visitorstatstop'
        ) return;

        $event->preventDefault();
        $event->stopPropagation();

        $syntax = trim((string)($data['match'] ?? ''));
        if ($syntax === '') {
            $syntax = '{{visitorstatstop>30d#10#}}';
        }

        $node = new Node('dwplugin_block');
        $node->attr('class', 'dwplugin');
        $node->attr('data-pluginname', 'visitorstatstop');

        $textNode = new Node('text');
        $textNode->setText($syntax);
        $node->addChild($textNode);

        $data['renderer']->addToNodestack($node);
    }

    public function handleParseUnknown(Doku_Event $event)
    {
        $type = (string)($event->data['node']['type'] ?? '');
        if ($type !== 'visitorstatstop') return;

        $event->data['newNode'] = new VisitorstatsNode($event->data['node'], $event->data['parent']);
        $event->preventDefault();
        $event->stopPropagation();
    }
}
