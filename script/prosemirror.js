(function () {
    function initializeVisitorstatsProsemirror() {
        if (window.__visitorstatsProsemirrorInitialized) return;
        if (!window.Prosemirror || !window.Prosemirror.classes) return;
        window.__visitorstatsProsemirrorInitialized = true;

        const {classes: {MenuItem, AbstractMenuItemDispatcher}} = window.Prosemirror;

        function isAdmin() {
            return !!(window.JSINFO && JSINFO.plugins && JSINFO.plugins.visitorstats && JSINFO.plugins.visitorstats.is_admin);
        }

        function hiddenMenuItem() {
            return new MenuItem({
                label: '',
                render: () => {
                    const el = document.createElement('span');
                    el.style.display = 'none';
                    return el;
                },
                command: () => false
            });
        }

        window.Prosemirror.pluginSchemas.push((nodes, marks) => {
            nodes = nodes.addToEnd('visitorstats', {
                group: 'protected_block',
                inline: false,
                selectable: true,
                draggable: true,
                defining: true,
                isolating: true,
                code: true,
                attrs: {
                    syntax: {default: '{{visitorstats>30d#15##6m}}'}
                },
                toDOM: (node) => ['pre', {class: 'dwplugin', 'data-pluginname': 'visitorstats'}, node.attrs.syntax],
                parseDOM: [{
                    tag: 'pre.dwplugin[data-pluginname="visitorstats"]',
                    getAttrs: (dom) => ({syntax: (dom.textContent || '{{visitorstats>30d#15##6m}}').trim()})
                }]
            });
            return {nodes, marks};
        });

        function parseSyntax(syntax) {
            const match = String(syntax || '').trim().match(/^\{\{visitorstats>(.*?)\}\}$/i);
            if (!match) return null;
            const parts = match[1].split('#');
            return {
                period: String(parts[0] || '30d').trim() || '30d',
                limit: String(parts[1] || '15').trim() || '15',
                namespaces: String(parts[2] || '').trim(),
                maxWindow: String(parts[3] || '6m').trim() || '6m'
            };
        }

        function buildSyntax(values) {
            const period = String(values.period || '30d').trim() || '30d';
            const limit = String(values.limit || '15').trim() || '15';
            const namespaces = String(values.namespaces || '').trim();
            const maxWindow = String(values.maxWindow || '6m').trim() || '6m';
            return `{{visitorstats>${period}#${limit}#${namespaces}#${maxWindow}}}`;
        }

        function labelFromValues(values) {
            const parts = [`VisitorStats: ${values.period}`];
            parts.push(`${values.limit} pages`);
            if (values.namespaces) parts.push(values.namespaces);
            parts.push(`max ${values.maxWindow}`);
            return parts.join(' | ');
        }

        function getIcon() {
            const wrapper = document.createElement('span');
            wrapper.className = 'menuicon';
            wrapper.textContent = 'VS';
            wrapper.style.fontWeight = '700';
            wrapper.style.fontSize = '11px';
            wrapper.style.letterSpacing = '0.04em';
            return wrapper;
        }

        function isLegacyVisitorstatsPluginNode(node) {
            return !!(
                node &&
                node.type &&
                (node.type.name === 'dwplugin_inline' || node.type.name === 'dwplugin_block') &&
                node.attrs &&
                node.attrs['data-pluginname'] === 'visitorstats'
            );
        }

        function isVisitorstatsNode(node) {
            return !!(node && node.type && node.type.name === 'visitorstats') || isLegacyVisitorstatsPluginNode(node);
        }

        function syntaxFromNode(node) {
            if (!node) return '{{visitorstats>30d#15##6m}}';
            if (node.type && node.type.name === 'visitorstats') {
                return String((node.attrs && node.attrs.syntax) || '{{visitorstats>30d#15##6m}}');
            }
            return String(node.textContent || '{{visitorstats>30d#15##6m}}');
        }

        function createVisitorstatsNode(schema, syntax) {
            const normalized = String(syntax || '{{visitorstats>30d#15##6m}}').trim() || '{{visitorstats>30d#15##6m}}';
            if (schema.nodes.visitorstats) {
                return schema.nodes.visitorstats.createChecked({syntax: normalized});
            }
            const fallback = schema.nodes.dwplugin_block;
            if (!fallback) return null;
            return fallback.createChecked(
                {class: 'dwplugin', 'data-pluginname': 'visitorstats'},
                schema.text(normalized)
            );
        }

        function findVisitorstatsAtSelection(state) {
            const {selection} = state;
            if (isVisitorstatsNode(selection.node)) {
                return {node: selection.node, pos: selection.from};
            }
            const $from = selection.$from;
            if ($from.depth > 0 && isVisitorstatsNode($from.parent)) {
                return {node: $from.parent, pos: $from.before($from.depth)};
            }
            if (isVisitorstatsNode($from.nodeBefore)) {
                return {node: $from.nodeBefore, pos: $from.pos - $from.nodeBefore.nodeSize};
            }
            if (isVisitorstatsNode($from.nodeAfter)) {
                return {node: $from.nodeAfter, pos: $from.pos};
            }
            return null;
        }

        function insertVisitorstatsBlock(view, pluginNode) {
            const state = view.state;
            const {$from} = state.selection;
            const index = $from.index();

            if ($from.parent.canReplaceWith(index, index, pluginNode.type)) {
                view.dispatch(state.tr.replaceSelectionWith(pluginNode));
                return true;
            }

            for (let depth = $from.depth; depth > 0; depth -= 1) {
                const insertPos = $from.after(depth);
                try {
                    view.dispatch(state.tr.insert(insertPos, pluginNode));
                    return true;
                } catch (e) {
                }
            }
            return false;
        }

        function showDialog(initialValues, onSubmit) {
            const values = {
                period: '30d',
                limit: '15',
                namespaces: '',
                maxWindow: '6m',
                ...initialValues
            };
            const periods = ['1d', '7d', '30d', '90d', '6m', '1y', 'thisyear', 'all'];

            const $dialog = jQuery('<div title="VisitorStats"></div>');
            $dialog.append('<label>Periode initiale</label>');
            const $period = jQuery('<select class="edit" style="width:100%;"></select>');
            periods.forEach((value) => {
                const label = value;
                $period.append(jQuery('<option></option>').attr('value', value).text(label));
            });
            $period.val(values.period);
            $dialog.append($period);

            $dialog.append('<label style="display:block;margin-top:8px;">Nombre de pages</label>');
            const $limit = jQuery('<input type="number" min="1" max="100" class="edit" style="width:100%;" />').val(values.limit);
            $dialog.append($limit);

            $dialog.append('<label style="display:block;margin-top:8px;">Namespaces</label>');
            const $namespaces = jQuery('<input type="text" class="edit" style="width:100%;" />').val(values.namespaces);
            $dialog.append($namespaces);
            $dialog.append('<div style="font-size:.9em;color:#555;margin-top:4px;">Exemple: faq ou faq,doc</div>');

            $dialog.append('<label style="display:block;margin-top:8px;">Duree maximale</label>');
            const $maxWindow = jQuery('<select class="edit" style="width:100%;"></select>');
            periods.forEach((value) => {
                const label = value;
                $maxWindow.append(jQuery('<option></option>').attr('value', value).text(label));
            });
            $maxWindow.val(values.maxWindow);
            $dialog.append($maxWindow);

            $dialog.dialog({
                modal: true,
                width: 460,
                close: function () {
                    jQuery(this).dialog('destroy').remove();
                },
                buttons: [
                    {
                        text: 'Valider',
                        click: function () {
                            onSubmit({
                                period: String($period.val() || '30d').trim() || '30d',
                                limit: String($limit.val() || '15').trim() || '15',
                                namespaces: String($namespaces.val() || '').trim(),
                                maxWindow: String($maxWindow.val() || '6m').trim() || '6m'
                            });
                            jQuery(this).dialog('close');
                        }
                    },
                    {
                        text: 'Annuler',
                        click: function () {
                            jQuery(this).dialog('close');
                        }
                    }
                ]
            });
        }

        class VisitorstatsNodeView {
            constructor(node, view, getPos) {
                this.node = node;
                this.view = view;
                this.getPos = getPos;
                this.dom = document.createElement('div');
                this.dom.className = 'plugin_visitorstats pm_visitorstats_node nodeHasForm';
                this.dom.setAttribute('contenteditable', 'false');
                this.dom.style.padding = '10px 12px';
                this.dom.style.border = '1px solid #c9d2e3';
                this.dom.style.borderRadius = '10px';
                this.dom.style.background = '#f8fbff';
                this.dom.style.cursor = isAdmin() ? 'pointer' : 'default';
                this.render();

                if (isAdmin()) {
                    this.dom.addEventListener('click', (event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        this.openEditor();
                    });
                }
            }

            render() {
                const parsed = parseSyntax(syntaxFromNode(this.node)) || {
                    period: '30d',
                    limit: '15',
                    namespaces: '',
                    maxWindow: '6m'
                };
                this.dom.textContent = labelFromValues(parsed);
                this.dom.setAttribute('title', syntaxFromNode(this.node));
            }

            openEditor() {
                if (!isAdmin()) return;
                const parsed = parseSyntax(syntaxFromNode(this.node)) || {
                    period: '30d',
                    limit: '15',
                    namespaces: '',
                    maxWindow: '6m'
                };
                showDialog(parsed, (values) => {
                    const syntax = buildSyntax(values);
                    const replacement = createVisitorstatsNode(this.view.state.schema, syntax);
                    if (!replacement) return;
                    const pos = this.getPos();
                    this.view.dispatch(this.view.state.tr.replaceWith(pos, pos + this.node.nodeSize, replacement));
                    this.view.focus();
                });
            }

            update(node) {
                if (!isVisitorstatsNode(node)) return false;
                this.node = node;
                this.render();
                return true;
            }

            selectNode() { this.dom.classList.add('ProseMirror-selectednode'); }
            deselectNode() { this.dom.classList.remove('ProseMirror-selectednode'); }
            stopEvent() { return true; }
            ignoreMutation() { return true; }
        }

        class VisitorstatsMenuItemDispatcher extends AbstractMenuItemDispatcher {
            static isAvailable(schema) {
                return isAdmin() && !!(schema.nodes.visitorstats || schema.nodes.dwplugin_block);
            }

            static getMenuItem(schema) {
                if (!this.isAvailable(schema)) return hiddenMenuItem();
                return new MenuItem({
                    label: 'VisitorStats',
                    icon: getIcon(),
                    command: (state, dispatch, view) => {
                        const existing = findVisitorstatsAtSelection(state);
                        if (!dispatch || !view) return true;

                        let initialValues = {period: '30d', limit: '15', namespaces: '', maxWindow: '6m'};
                        if (existing) {
                            const parsed = parseSyntax(syntaxFromNode(existing.node));
                            if (parsed) initialValues = parsed;
                        }

                        showDialog(initialValues, (values) => {
                            const syntax = buildSyntax(values);
                            const pluginNode = createVisitorstatsNode(schema, syntax);
                            if (!pluginNode) return;

                            if (existing) {
                                view.dispatch(view.state.tr.replaceWith(existing.pos, existing.pos + existing.node.nodeSize, pluginNode));
                            } else if (!insertVisitorstatsBlock(view, pluginNode)) {
                                const endPos = view.state.doc.content.size;
                                view.dispatch(view.state.tr.insert(endPos, pluginNode));
                            }
                            view.focus();
                        });

                        return true;
                    }
                });
            }
        }

        window.Prosemirror.pluginNodeViews.visitorstats = (node, view, getPos) => new VisitorstatsNodeView(node, view, getPos);

        const originalInline = window.Prosemirror.pluginNodeViews.dwplugin_inline;
        window.Prosemirror.pluginNodeViews.dwplugin_inline = (node, view, getPos) => {
            if (isLegacyVisitorstatsPluginNode(node)) return new VisitorstatsNodeView(node, view, getPos);
            return typeof originalInline === 'function' ? originalInline(node, view, getPos) : undefined;
        };

        const originalBlock = window.Prosemirror.pluginNodeViews.dwplugin_block;
        window.Prosemirror.pluginNodeViews.dwplugin_block = (node, view, getPos) => {
            if (isLegacyVisitorstatsPluginNode(node)) return new VisitorstatsNodeView(node, view, getPos);
            return typeof originalBlock === 'function' ? originalBlock(node, view, getPos) : undefined;
        };

        if (isAdmin()) {
            window.Prosemirror.pluginMenuItemDispatchers.push(VisitorstatsMenuItemDispatcher);
        }
    }

    jQuery(document).on('PROSEMIRROR_API_INITIALIZED', initializeVisitorstatsProsemirror);
    initializeVisitorstatsProsemirror();
})();
