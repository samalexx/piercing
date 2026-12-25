// Vendored QR encoder/decoder round-trip, no network or application data.
const assert = require('node:assert/strict');
const {randomBytes} = require('node:crypto');
const encode = require('../../frontend/app/js/vendor/qrcode-generator-1.4.4.js');
const decode = require('../../frontend/app/js/vendor/jsqr-1.4.0.js');

for (let sample = 0; sample < 12; sample++) {
    const payload = 'SOROUSH-GC1:' + randomBytes(16).toString('hex').toUpperCase() + '.' +
        randomBytes(16).toString('hex').toUpperCase();
    const qr = encode(0, 'M');
    qr.addData(payload, 'Byte');
    qr.make();
    const scale = 5, count = qr.getModuleCount(), size = (count + 8) * scale;
    const rgba = new Uint8ClampedArray(size * size * 4).fill(255);
    for (let y = 0; y < count; y++) for (let x = 0; x < count; x++) {
        if (!qr.isDark(y, x)) continue;
        for (let yy = 0; yy < scale; yy++) for (let xx = 0; xx < scale; xx++) {
            const index = ((y + 4) * scale + yy) * size * 4 + ((x + 4) * scale + xx) * 4;
            rgba[index] = rgba[index+1] = rgba[index+2] = 0;
        }
    }
    const result = decode(rgba, size, size, {inversionAttempts:'dontInvert'});
    assert.equal(result?.data, payload, 'server token round trip with quiet zone');
}
console.log('PASS: 12 signed-shaped QR payloads render and decode with bundled libraries.');


// Frontend manual-code normalization contract; load the actual browser script without DOM operations.
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const context = {window:{addEventListener(){}},document:{addEventListener(){}}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../frontend/app/js/certificates.js'),'utf8'),context);
const manual = context.Certificates.normalizeManualCode;
const canonical = '0123456789ABCDEF1234567890ABCDEF';
const blocks = canonical.toLowerCase().match(/.{8}/g);
const grouped = blocks.join('-');
const valid = [
    canonical, canonical.toLowerCase(), grouped,
    blocks[0]+'-'+blocks[1]+' '+blocks[2]+'-'+blocks[3],
    blocks[0]+'-'+blocks[1]+'\n'+blocks[2]+'-'+blocks[3],
    blocks[0]+'-'+blocks[1]+blocks[2]+'-'+blocks[3],
    blocks[0]+'\u2011'+blocks[1]+'\u00a0'+blocks[2]+'\u2013'+blocks[3],
    '\u202f'+blocks[0]+' \u2014 '+blocks[1]+'\r\n'+blocks[2]+'\u2212'+blocks[3]+'\u00a0'
];
for (const value of valid) assert.equal(manual(value),canonical);
const invalid = [canonical.slice(1),canonical+'0',canonical.slice(0,7)+'-'+canonical.slice(7),
    grouped.replaceAll('-','--'),grouped+':','\0'+canonical,canonical+'\v',
    'https://example.test/'+grouped,'SOROUSH-GC1:'+grouped,
    'SOROUSH-GC1:'+canonical+'.'+'A'.repeat(32)];
for (const value of invalid) assert.equal(manual(value),null);
assert.equal(context.Certificates.validQr('SOROUSH-GC1:'+canonical+'.'+'A'.repeat(32)),true);
console.log('PASS: 8 valid manual-code paste variants, 10 malformed or signed inputs rejected by manual parser.');
