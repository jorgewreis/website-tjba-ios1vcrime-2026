'use strict';
const fs = require('node:fs');
const crypto = require('node:crypto');

function loadModels({ only, order, currentPath, alternativePath, alternativeSha256 }) {
    only = only || '';
    order = order || 'atual-primeiro';
    if (!['', 'atual', 'alternativo'].includes(only)) throw new Error('PDFI_COMPARE_ONLY deve ser atual ou alternativo.');
    if (!['atual-primeiro', 'alternativo-primeiro'].includes(order)) throw new Error('PDFI_COMPARE_ORDER deve ser atual-primeiro ou alternativo-primeiro.');
    const names = only ? [only] : order === 'atual-primeiro' ? ['atual', 'alternativo'] : ['alternativo', 'atual'];
    if (names.includes('alternativo') && (!alternativePath || !/^[a-f0-9]{64}$/.test(alternativeSha256 || ''))) {
        throw new Error('Informe PDFI_ALTERNATIVE_MODEL e PDFI_ALTERNATIVE_MODEL_SHA256 do gzip alternativo.');
    }
    return names.map(name => {
        const target = name === 'atual' ? currentPath : fs.realpathSync(alternativePath);
        const stat = fs.statSync(target);
        if (!stat.isFile() || stat.size < 2 || stat.size > 16 * 1024 * 1024) throw new Error('Modelo precisa ser gzip de até 16 MiB.');
        const data = fs.readFileSync(target);
        if (data.length < 2 || data.length > 16 * 1024 * 1024 || data[0] !== 0x1f || data[1] !== 0x8b) throw new Error('Modelo precisa ser gzip de até 16 MiB.');
        const sha256 = crypto.createHash('sha256').update(data).digest('hex');
        if (name === 'alternativo' && sha256 !== alternativeSha256) throw new Error('Hash do modelo alternativo diverge.');
        return { name, data, sha256 };
    });
}

module.exports = { loadModels };
