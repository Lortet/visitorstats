if (typeof window.toolbar !== 'undefined') {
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

    function buildVisitorstatsSyntax(values, tag) {
        const period = String(values.period || '30d').trim() || '30d';
        const limit = String(values.limit || '10').trim() || '10';
        const namespaces = String(values.namespaces || '').trim();
        return '{{' + tag + '>' + period + '#' + limit + '#' + namespaces + '}}';
    }

    function insertAtSelection(area, text) {
        const selection = DWgetSelection(area);
        const before = area.value.substring(0, selection.start);
        const after = area.value.substring(selection.end);
        area.value = before + text + after;

        const pos = before.length + text.length;
        area.focus();
        area.setSelectionRange(pos, pos);
    }

    function openVisitorstatsDialog(onSubmit, tag) {
        const i18n = (window.LANG && LANG.plugins && LANG.plugins.visitorstats) ? LANG.plugins.visitorstats : {};
        const title = i18n.toolbar_popup_top_title || 'VisitorStats Top pages';
        const insertLabel = i18n.toolbar_insert || 'Insert';
        const cancelLabel = i18n.toolbar_cancel || 'Cancel';
        const periodLabel = i18n.toolbar_period || 'Initial period';
        const limitLabel = i18n.toolbar_limit || 'Number of pages';
        const namespacesLabel = i18n.toolbar_namespaces || 'Namespaces';
        const namespacesHelp = i18n.toolbar_namespaces_help || 'Example: faq or faq,doc';
        const periods = ['1d', '7d', '30d', '90d', '6m', '1y', 'thisyear', 'all'];

        const $dialog = jQuery('<div title="' + title + '"></div>');
        $dialog.append('<label>' + periodLabel + '</label>');
        const $period = jQuery('<select class="edit" style="width:100%;"></select>');
        periods.forEach((value) => {
            $period.append(jQuery('<option></option>').attr('value', value).text(value));
        });
        $period.val('30d');
        $dialog.append($period);

        $dialog.append('<label style="display:block;margin-top:8px;">' + limitLabel + '</label>');
        const $limit = jQuery('<input type="number" min="1" max="100" class="edit" style="width:100%;" />').val('10');
        $dialog.append($limit);

        $dialog.append('<label style="display:block;margin-top:8px;">' + namespacesLabel + '</label>');
        const $namespaces = jQuery('<input type="text" class="edit" style="width:100%;" />');
        $dialog.append($namespaces);
        $dialog.append('<div style="font-size:.9em;color:#555;margin-top:4px;">' + namespacesHelp + '</div>');

        $dialog.dialog({
            modal: true,
            width: 460,
            close: function () {
                jQuery(this).dialog('destroy').remove();
            },
            buttons: [
                {
                    text: insertLabel,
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
                    text: cancelLabel,
                    click: function () {
                        jQuery(this).dialog('close');
                    }
                }
            ]
        });
    }

    function addVisitorstatsToolbarAction($btn, props, edid, tag) {
        $btn.on('click', function (e) {
            e.preventDefault();

            const area = document.getElementById(edid);
            if (!area) return;

            const submit = function (values) {
                insertAtSelection(area, buildVisitorstatsSyntax(values, tag));
            };

            if (typeof jQuery !== 'undefined' && jQuery.fn && typeof jQuery.fn.dialog === 'function') {
                openVisitorstatsDialog(submit, tag);
                return;
            }

            submit({period: '30d', limit: '10', namespaces: ''});
        });
    }

    function addBtnActionVisitorStatsTopPlugin($btn, props, edid) {
        addVisitorstatsToolbarAction($btn, props, edid, 'visitorstatstop');
    }

    if (shouldShowInEditorMenu()) {
        toolbar[toolbar.length] = {
            type: 'VisitorStatsTopPlugin',
            title: (window.LANG && LANG.plugins && LANG.plugins.visitorstats && LANG.plugins.visitorstats.toolbar_top_button) || 'VisitorStats Top pages',
            icon: '../../plugins/visitorstats/images/chart-top.svg'
        };
    }
}
