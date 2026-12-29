ENat.settingsEditor = function (form, edited) {
    'use strict';
    const fields = {
        families: ['IPv4', 'IPv6'], modes: ['DNAT', 'Firewall'], protocols: ['TCP', 'UDP'],
        addressTypes: ['Static', 'Dynamic', 'Direct'], addressCategories: ['GlobalUnicast', 'Private', 'Shared', 'ULA']
    };
    const sharing = ['Addresses', 'Ports', 'Combined'];
    let draft;

    function checkbox(label, on, change) {
        return $('<input type="checkbox">').attr('aria-label', label).prop('checked', on)
            .on('change', function () {
                change(this.checked);
                edited();
            });
    }

    function ruleEditor(rule, index) {
        const box = $('<div class="well well-sm">').appendTo('#en-rules');
        $('<button type="button" class="btn btn-danger btn-xs pull-right">Remove rule</button>')
            .on('click', () => {
                draft.rules.splice(index, 1);
                renderRules();
                edited();
            }).appendTo(box);
        $('<label class="checkbox-inline">').append(checkbox('Enabled', rule.enabled, on => rule.enabled = on), ' Enabled').appendTo(box);
        const name = $('<input type="text" class="form-control" required>').val(rule.name)
            .on('input', function () { rule.name = this.value; edited(); });
        $('<div class="form-group">').append($('<label>Rule name</label>').attr('for', 'en-rule-' + index),
            name.attr('id', 'en-rule-' + index)).appendTo(box);
        for (const [key, values] of Object.entries(fields)) {
            const line = $('<div class="form-group">').appendTo(box);
            $('<strong>').text(key === 'addressCategories' ? 'Address categories' :
                key === 'addressTypes' ? 'Address types' : key[0].toUpperCase() + key.slice(1)).appendTo(line);
            for (const value of values) {
                const control = checkbox(value, rule[key].includes(value), on => {
                    rule[key] = on ? rule[key].concat(value) : rule[key].filter(v => v !== value);
                });
                line.append(' ', $('<label class="checkbox-inline">').append(control, value));
            }
        }
        const row = $('<div class="clearfix">').appendTo(box);
        for (const key of ['externalCIDRs', 'targetCIDRs', 'externalPorts', 'targetPorts']) {
            const id = 'en-' + key + '-' + index;
            const label = (key.startsWith('external') ? 'External' : 'Target') + (key.endsWith('Ports') ? ' ports' : ' CIDRs');
            const input = $('<input type="text" class="form-control">').attr('id', id).prop('required', key === 'externalPorts')
                .val((rule[key] || []).join(', ')).on('input', function () {
                    if (this.value.trim()) rule[key] = this.value.split(',').map(value => value.trim());
                    else delete rule[key];
                    edited();
                });
            $('<div class="col-sm-6 form-group">').append($('<label>').attr('for', id).text(label), input).appendTo(row);
        }
    }

    function renderRules() {
        $('#en-rules').empty();
        draft.rules.forEach(ruleEditor);
    }

    $('#en-add').on('click', () => {
        draft.rules.push({
            name: '', enabled: false, families: ['IPv4'], modes: ['DNAT'], protocols: ['TCP'],
            addressTypes: ['Static'], addressCategories: ['GlobalUnicast'], externalPorts: []
        });
        renderRules();
        $('#en-rules input[required]').filter('[id^="en-rule-"]').last().trigger('focus');
        edited();
    });

    function renderSharing() {
        const table = $('#en-sharing').empty();
        for (const family of fields.families) {
            for (const addressType of ['Static', 'Dynamic']) {
                for (const protocol of fields.protocols) {
                    const label = [family, addressType, protocol].join(' · ');
                    const row = $('<tr>').append($('<th scope="row">').text(label)).appendTo(table);
                    const profile = draft.sharing.find(p => p.family === family && p.addressType === addressType &&
                        p.protocol === protocol) || {family, mode: 'DNAT', protocol, addressType, multipleExternalEntries: []};
                    for (const mode of sharing) {
                        const control = checkbox(label + ' ' + mode, profile.multipleExternalEntries.includes(mode), on => {
                            const list = profile.multipleExternalEntries;
                            profile.multipleExternalEntries = on ? list.concat(mode) : list.filter(v => v !== mode);
                            if (on && !draft.sharing.includes(profile)) draft.sharing.push(profile);
                            if (!profile.multipleExternalEntries.length) draft.sharing = draft.sharing.filter(p => p !== profile);
                        });
                        row.append($('<td>').append(control));
                    }
                }
            }
        }
    }

    form.find('input[name]').on('input', function () {
        draft[this.name] = this.type === 'number' ? this.valueAsNumber : this.value;
        edited();
    });

    return function render(policy) {
        draft = policy;
        renderRules();
        renderSharing();
    };
};
