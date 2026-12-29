ENat.validRevision = value => typeof value === 'string' && /^(0|[1-9][0-9]*)$/.test(value);
ENat.yes = value => value === true ? 'Yes' : value === false ? 'No' : 'Unknown';

ENat.renderRisks = function (container, title, items) {
    const block = $('<div>').appendTo(container);
    const count = Array.isArray(items) ? items.length : 'Unknown';
    block.append($('<p>').text(title + ': ' + (count === 0 ? 'No risks reported' : count)));
    if (!Array.isArray(items)) return;
    for (const item of items) {
        const ids = Array.isArray(item?.mappingIds) ? item.mappingIds : [];
        block.append($('<p>').text([item?.scope || 'Unknown', item?.reason || 'Unknown', ...ids].join(' · ')));
        // Gateway deviations can identify residual entries without any mapping IDs.
        const deviations = item?.deviations;
        if (Array.isArray(deviations) && deviations.length) {
            block.append($('<details>').append(
                $('<summary>').text('Deviations (' + deviations.length + ')'),
                $('<pre>').text(JSON.stringify(deviations, null, 2))));
        }
    }
};
