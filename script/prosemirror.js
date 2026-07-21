(function () {
    function initializeVisitorstatsProsemirror() {
        if (window.__visitorstatsProsemirrorInitialized) return;
        if (!window.Prosemirror || !window.Prosemirror.classes) return;
        window.__visitorstatsProsemirrorInitialized = true;

        const {classes: {MenuItem, AbstractMenuItemDispatcher}} = window.Prosemirror;
        const manualMenuItems = new WeakMap();

        function shouldShowInEditorMenu() {
            const raw = window.JSINFO &&
                JSINFO.plugins &&
                JSINFO.plugins.visitorstats
                ? JSINFO.plugins.visitorstats.show_in_editor_menu
                : true;

            if (typeof raw === 'boolean') return raw;
            const normalized = String(raw).trim().toLowerCase();
            return !(normalized === '0' || normalized === 'false' || normalized === 'off' || normalized === 'no');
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

        function getPluginBlockLabel() {
            return (window.LANG && LANG.plugins && LANG.plugins.prosemirror && LANG.plugins.prosemirror['label:pluginBlock']) || 'Plugin block';
        }

        function findPluginBlockDropdown(menubar) {
            if (!menubar) return null;
            const dropdowns = menubar.querySelectorAll('.menuitem.dropdown');
            const pluginBlockLabel = String(getPluginBlockLabel()).trim().toLowerCase();
            let found = null;

            dropdowns.forEach((dropdown) => {
                if (found) return;
                const labelEl = dropdown.querySelector(':scope > .menulabel');
                const text = String((labelEl && labelEl.textContent) || '').trim().toLowerCase();
                const title = String((labelEl && labelEl.getAttribute('title')) || '').trim().toLowerCase();
                if (text === pluginBlockLabel || title === pluginBlockLabel) {
                    found = dropdown;
                }
            });

            return found;
        }

        window.Prosemirror.pluginSchemas.push((nodes, marks) => {
            nodes = nodes.addToEnd('visitorstatstop', {
                group: 'protected_block',
                inline: false,
                selectable: true,
                draggable: true,
                defining: true,
                isolating: true,
                code: true,
                attrs: {
                    syntax: {default: '{{visitorstatstop>30d#10#}}'}
                },
                toDOM: (node) => ['pre', {class: 'dwplugin', 'data-pluginname': 'visitorstatstop'}, node.attrs.syntax],
                parseDOM: [{
                    tag: 'pre.dwplugin[data-pluginname="visitorstatstop"]',
                    getAttrs: (dom) => ({syntax: (dom.textContent || '{{visitorstatstop>30d#10#}}').trim()})
                }]
            });
            return {nodes, marks};
        });

        function isTopSyntax(syntax) {
            return /^\s*\{\{visitorstatstop>.*\}\}\s*$/i.test(String(syntax || ''));
        }

        function parseTopSyntax(syntax) {
            const match = String(syntax || '').trim().match(/^\{\{visitorstatstop>(.*?)\}\}$/i);
            if (!match) return null;
            const parts = match[1].split('#');
            return {
                period: String(parts[0] || '30d').trim() || '30d',
                limit: String(parts[1] || '10').trim() || '10',
                namespaces: String(parts[2] || '').trim()
            };
        }

        function buildTopSyntax(values) {
            const period = String(values.period || '30d').trim() || '30d';
            const limit = String(values.limit || '10').trim() || '10';
            const namespaces = String(values.namespaces || '').trim();
            return `{{visitorstatstop>${period}#${limit}#${namespaces}}}`;
        }

        function topLabelFromValues(values) {
            const parts = [`Top pages: ${values.period}`];
            parts.push(`${values.limit} pages`);
            if (values.namespaces) parts.push(values.namespaces);
            return parts.join(' | ');
        }

        function getTopIcon() {
            const wrapper = document.createElement('span');
            wrapper.className = 'menuicon';
            wrapper.textContent = 'TOP';
            wrapper.style.fontWeight = '700';
            wrapper.style.fontSize = '10px';
            wrapper.style.letterSpacing = '0.04em';
            return wrapper;
        }

        function isLegacyVisitorstatsTopPluginNode(node) {
            const syntax = String((node && node.textContent) || (node && node.attrs && node.attrs.syntax) || '').trim();
            return !!(
                node &&
                node.type &&
                (node.type.name === 'dwplugin_inline' || node.type.name === 'dwplugin_block') &&
                (
                    (node.attrs && node.attrs['data-pluginname'] === 'visitorstatstop') ||
                    isTopSyntax(syntax)
                )
            );
        }

        function isVisitorstatsTopNode(node) {
            return !!(node && node.type && node.type.name === 'visitorstatstop') || isLegacyVisitorstatsTopPluginNode(node);
        }

        function syntaxFromNode(node) {
            if (!node) return '{{visitorstatstop>30d#10#}}';
            if (node.type && node.type.name === 'visitorstatstop') {
                return String((node.attrs && node.attrs.syntax) || '{{visitorstatstop>30d#10#}}');
            }
            if (isLegacyVisitorstatsTopPluginNode(node)) {
                return String((node.textContent || (node.attrs && node.attrs.syntax) || '{{visitorstatstop>30d#10#}}')).trim();
            }
            return String(node.textContent || '{{visitorstatstop>30d#10#}}');
        }

        function createVisitorstatsTopNode(schema, syntax) {
            const normalized = String(syntax || '{{visitorstatstop>30d#10#}}').trim() || '{{visitorstatstop>30d#10#}}';
            if (schema.nodes.visitorstatstop) {
                return schema.nodes.visitorstatstop.createChecked({syntax: normalized});
            }
            const fallback = schema.nodes.dwplugin_block;
            if (!fallback) return null;
            return fallback.createChecked(
                {class: 'dwplugin', 'data-pluginname': 'visitorstatstop'},
                schema.text(normalized)
            );
        }

        function findVisitorstatsTopAtSelection(state) {
            const {selection} = state;
            if (isVisitorstatsTopNode(selection.node)) {
                return {node: selection.node, pos: selection.from};
            }
            const $from = selection.$from;
            if ($from.depth > 0 && isVisitorstatsTopNode($from.parent)) {
                return {node: $from.parent, pos: $from.before($from.depth)};
            }
            if (isVisitorstatsTopNode($from.nodeBefore)) {
                return {node: $from.nodeBefore, pos: $from.pos - $from.nodeBefore.nodeSize};
            }
            if (isVisitorstatsTopNode($from.nodeAfter)) {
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
                limit: '10',
                namespaces: '',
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
                                limit: String($limit.val() || '10').trim() || '10',
                                namespaces: String($namespaces.val() || '').trim()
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

        function getCurrentEditorView() {
            return window.Prosemirror && window.Prosemirror.view ? window.Prosemirror.view : null;
        }

        class VisitorstatsTopNodeView {
            constructor(node, view, getPos) {
                this.node = node;
                this.view = view;
                this.getPos = getPos;
                this.dom = document.createElement('div');
                this.dom.__visitorstatsNodeView = this;
                this.dom.className = 'plugin_visitorstatstop pm_visitorstatstop_node nodeHasForm';
                this.dom.setAttribute('contenteditable', 'false');
                this.dom.style.padding = '10px 12px';
                this.dom.style.border = '1px solid #d9d4b2';
                this.dom.style.borderRadius = '10px';
                this.dom.style.background = '#fffdf4';
                this.dom.style.cursor = 'pointer';
                this.render();

                this.dom.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    this.openEditor();
                });
            }

            render() {
                const parsed = parseTopSyntax(syntaxFromNode(this.node)) || {
                    period: '30d',
                    limit: '10',
                    namespaces: ''
                };
                this.dom.textContent = topLabelFromValues(parsed);
                this.dom.setAttribute('title', syntaxFromNode(this.node));
            }

            openEditor() {
                const parsed = parseTopSyntax(syntaxFromNode(this.node)) || {
                    period: '30d',
                    limit: '10',
                    namespaces: ''
                };
                showDialog(parsed, (values) => {
                    const syntax = buildTopSyntax(values);
                    const replacement = createVisitorstatsTopNode(this.view.state.schema, syntax);
                    if (!replacement) return;
                    const pos = this.getPos();
                    this.view.dispatch(this.view.state.tr.replaceWith(pos, pos + this.node.nodeSize, replacement));
                    this.view.focus();
                });
            }

            update(node) {
                if (!isVisitorstatsTopNode(node)) return false;
                this.node = node;
                this.render();
                return true;
            }

            selectNode() { this.dom.classList.add('ProseMirror-selectednode'); }
            deselectNode() { this.dom.classList.remove('ProseMirror-selectednode'); }
            stopEvent() { return true; }
            ignoreMutation() { return true; }
        }

        class VisitorstatsTopMenuItemDispatcher extends AbstractMenuItemDispatcher {
            static isAvailable(schema) {
                return !!(schema.nodes.visitorstatstop || schema.nodes.dwplugin_block);
            }

            static getMenuItem(schema) {
                if (!this.isAvailable(schema)) return hiddenMenuItem();
                return new MenuItem({
                    label: 'VisitorStats Top pages',
                    icon: getTopIcon(),
                    command: (state, dispatch, view) => {
                        const existing = findVisitorstatsTopAtSelection(state);
                        if (!dispatch || !view) return true;

                        let initialValues = {period: '30d', limit: '10', namespaces: ''};
                        if (existing) {
                            const parsed = parseTopSyntax(syntaxFromNode(existing.node));
                            if (parsed) initialValues = parsed;
                        }

                        showDialog(initialValues, (values) => {
                            const syntax = buildTopSyntax(values);
                            const pluginNode = createVisitorstatsTopNode(schema, syntax);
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

        function createManualMenuItem(options) {
            const item = document.createElement('span');
            item.className = 'menuitem visitorstats-plugin-menuitem';
            item.appendChild(options.icon());

            const label = document.createElement('span');
            label.className = 'menulabel';
            label.textContent = options.label;
            label.setAttribute('title', options.label);
            item.appendChild(label);

            item.addEventListener('mousedown', (event) => {
                event.preventDefault();
                event.stopPropagation();
                options.command();
            });

            return item;
        }

        function runVisitorstatsMenuCommand(tag) {
            const view = getCurrentEditorView();
            if (!view || !view.state) return;

            const schema = view.state.schema;
            const state = view.state;
            const existing = findVisitorstatsTopAtSelection(state);

            let initialValues = {period: '30d', limit: '10', namespaces: ''};

            if (existing) {
                const parsed = parseTopSyntax(syntaxFromNode(existing.node));
                if (parsed) initialValues = parsed;
            }

            showDialog(initialValues, (values) => {
                const pluginNode = createVisitorstatsTopNode(schema, buildTopSyntax(values));
                if (!pluginNode) return;

                if (existing) {
                    view.dispatch(view.state.tr.replaceWith(existing.pos, existing.pos + existing.node.nodeSize, pluginNode));
                } else if (!insertVisitorstatsBlock(view, pluginNode)) {
                    const endPos = view.state.doc.content.size;
                    view.dispatch(view.state.tr.insert(endPos, pluginNode));
                }
                view.focus();
            });
        }

        function ensureManualPluginBlockMenuItems() {
            const wrappers = document.querySelectorAll('.prosemirror_wrapper');

            wrappers.forEach((wrapper) => {
                const menubar = wrapper.querySelector('.menubar');
                if (!menubar) return;

                const dropdown = findPluginBlockDropdown(menubar);
                if (!dropdown) return;

                const target = dropdown.querySelector('.dropdown_content');
                if (!target) return;

                let items = manualMenuItems.get(wrapper);
                if (!items) {
                    items = {
                        visitorstatstop: createManualMenuItem({
                            label: 'VisitorStats Top pages',
                            icon: getTopIcon,
                            command: () => runVisitorstatsMenuCommand('visitorstatstop')
                        })
                    };
                    manualMenuItems.set(wrapper, items);
                }

                if (!target.contains(items.visitorstatstop)) {
                    target.appendChild(items.visitorstatstop);
                }
            });
        }

        function installDelegatedEditorClick() {
            if (window.__visitorstatsDelegatedEditorClickInstalled) return;
            window.__visitorstatsDelegatedEditorClickInstalled = true;

            document.addEventListener('click', (event) => {
                const node = event.target && event.target.closest
                    ? event.target.closest('.pm_visitorstatstop_node')
                    : null;
                if (!node || !node.__visitorstatsNodeView || typeof node.__visitorstatsNodeView.openEditor !== 'function') {
                    return;
                }

                event.preventDefault();
                event.stopPropagation();
                node.__visitorstatsNodeView.openEditor();
            }, true);
        }

        function schedulePluginMenuSyncBurst() {
            const delays = [0, 50, 150, 400, 800];
            delays.forEach((delay) => {
                window.setTimeout(() => {
                    if (shouldShowInEditorMenu()) {
                        ensureManualPluginBlockMenuItems();
                    }
                }, delay);
            });
        }

        window.Prosemirror.pluginNodeViews.visitorstatstop = (node, view, getPos) => new VisitorstatsTopNodeView(node, view, getPos);

        const originalInline = window.Prosemirror.pluginNodeViews.dwplugin_inline;
        window.Prosemirror.pluginNodeViews.dwplugin_inline = (node, view, getPos) => {
            if (isLegacyVisitorstatsTopPluginNode(node)) return new VisitorstatsTopNodeView(node, view, getPos);
            return typeof originalInline === 'function' ? originalInline(node, view, getPos) : undefined;
        };

        const originalBlock = window.Prosemirror.pluginNodeViews.dwplugin_block;
        window.Prosemirror.pluginNodeViews.dwplugin_block = (node, view, getPos) => {
            if (isLegacyVisitorstatsTopPluginNode(node)) return new VisitorstatsTopNodeView(node, view, getPos);
            return typeof originalBlock === 'function' ? originalBlock(node, view, getPos) : undefined;
        };

        if (shouldShowInEditorMenu()) {
            window.Prosemirror.pluginMenuItemDispatchers.push(VisitorstatsTopMenuItemDispatcher);
        }

        installDelegatedEditorClick();
        schedulePluginMenuSyncBurst();
        jQuery(document).on('click focusin mouseenter', '.prosemirror_wrapper', schedulePluginMenuSyncBurst);
    }

    jQuery(document).on('PROSEMIRROR_API_INITIALIZED', initializeVisitorstatsProsemirror);
    initializeVisitorstatsProsemirror();
})();
