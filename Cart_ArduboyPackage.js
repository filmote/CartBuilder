// Helpers for complete .arduboy packages (zip of info.json, hex, data / save bins, images).
// Games stored this way have the .arduboy path in their 'hex' field. Needs JSZip.
var ArduboyPackage = (function () {

  // Lists that are built for the Arduboy Mini, identified by the ?file= URL parameter
  var MINI_LISTS = ['arduboy-mini.csv', 'arduboyfxc.csv'];

  function currentDevice() {
    var file = (new URLSearchParams(window.location.search).get('file') || '').toLowerCase();
    return MINI_LISTS.indexOf(file.split('/').pop()) !== -1 ? 'ArduboyMini' : 'ArduboyFX';
  }

  function isArduboy(path) {
    return /\.arduboy$/i.test(String(path || '').split('#')[0].split('?')[0]);
  }

  function findEntry(zip, name) {
    if (!name) return null;
    var exact = zip.file(name);
    if (exact) return exact;
    var base = name.split('/').pop().toLowerCase();
    return zip.filter(function (path) {
      return path.indexOf('__MACOSX') !== 0 && path.split('/').pop().toLowerCase() === base;
    })[0] || null;
  }

  // The binary for a device, falling back to the closest match, then the first one.
  function pickBinary(binaries, device) {
    var prefer = device === 'ArduboyMini' ? ['ArduboyMini', 'ArduboyFX', 'Arduboy']
               : device === 'Arduboy'     ? ['Arduboy', 'ArduboyFX', 'ArduboyMini']
               :                            ['ArduboyFX', 'Arduboy', 'ArduboyMini'];
    for (var i = 0; i < prefer.length; i++) {
      for (var j = 0; j < binaries.length; j++) {
        if ((binaries[j].device || 'ArduboyFX').toLowerCase() === prefer[i].toLowerCase()) return binaries[j];
      }
    }
    return binaries[0] || null;
  }

  // Fetches a .arduboy and returns { info, binary, hex (text), data (Uint8Array|null), save (Uint8Array|null) }.
  // The data / save bins are shared between devices, so a binary without its own uses another's.
  async function read(url, device) {
    var res = await fetch(url);
    if (!res.ok) throw new Error('Could not fetch ' + url + ' (HTTP ' + res.status + ')');
    var zip = await JSZip.loadAsync(await res.arrayBuffer());

    var infoEntry = findEntry(zip, 'info.json');
    if (!infoEntry) throw new Error(url + ' has no info.json');
    var info = JSON.parse((await infoEntry.async('string')).replace(/^\uFEFF/, ''));
    var binaries = info.binaries || [];
    var binary = pickBinary(binaries, device || currentDevice());
    if (!binary || !binary.filename) throw new Error(url + ' has no binaries in info.json');

    var hexEntry = findEntry(zip, binary.filename);
    if (!hexEntry) throw new Error(url + ' is missing ' + binary.filename);

    function shared(key) {
      if (binary[key]) return binary[key];
      for (var i = 0; i < binaries.length; i++) if (binaries[i][key]) return binaries[i][key];
      return '';
    }
    async function bytes(name) {
      if (!name) return null;
      var entry = findEntry(zip, name);
      if (!entry) throw new Error(url + ' is missing ' + name);
      return await entry.async('uint8array');
    }

    return {
      info: info,
      binary: binary,
      hex: await hexEntry.async('string'),
      data: await bytes(shared('flashdata')),
      save: await bytes(shared('flashsave'))
    };
  }

  return { currentDevice: currentDevice, isArduboy: isArduboy, pickBinary: pickBinary, read: read };
})();
