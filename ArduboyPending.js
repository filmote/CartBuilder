// Hands a .arduboy file from CreateTitle.php to CreateBuild.php.
// The file's bytes are kept in this browser's IndexedDB (no size issues with large data .bin files),
// tagged with the title ID it was loaded for.
var ArduboyPending = (function () {
  var DB = 'CartBuilder', STORE = 'pending', KEY = 'arduboy';
  var MAX_AGE_MS = 24 * 60 * 60 * 1000;   // ignore anything older than a day

  function open() {
    return new Promise(function (resolve, reject) {
      if (!window.indexedDB) { reject(new Error('IndexedDB is not available in this browser')); return; }
      var req = indexedDB.open(DB, 1);
      req.onupgradeneeded = function () { req.result.createObjectStore(STORE); };
      req.onsuccess = function () { resolve(req.result); };
      req.onerror = function () { reject(req.error); };
      req.onblocked = function () { reject(new Error('IndexedDB is blocked by another open tab')); };
    });
  }

  async function run(mode, fn) {
    var db = await open();
    return new Promise(function (resolve, reject) {
      var tx = db.transaction(STORE, mode);
      var req = fn(tx.objectStore(STORE));
      tx.oncomplete = function () { db.close(); resolve(req && req.result); };
      tx.onerror = function () { db.close(); reject(tx.error); };
      tx.onabort = function () { db.close(); reject(tx.error || new Error('IndexedDB transaction aborted')); };
    });
  }

  return {
    save: async function (file, titleId) {
      // Store plain bytes rather than the File object: more reliable across browsers.
      var bytes = await file.arrayBuffer();
      return run('readwrite', function (s) {
        return s.put({ bytes: bytes, name: file.name, titleId: String(titleId).trim(), saved: Date.now() }, KEY);
      });
    },
    // Returns the File if one was saved for this title recently, otherwise null.
    load: async function (titleId) {
      var rec = await run('readonly', function (s) { return s.get(KEY); });
      if (!rec) { console.info('ArduboyPending: nothing handed over from Create Title'); return null; }
      if (rec.titleId !== String(titleId).trim()) {
        console.info('ArduboyPending: saved file is for title ' + rec.titleId + ', this page is for ' + titleId);
        return null;
      }
      if (Date.now() - rec.saved > MAX_AGE_MS) { console.info('ArduboyPending: saved file is too old'); return null; }
      return new File([rec.bytes], rec.name);
    },
    clear: function () {
      return run('readwrite', function (s) { return s.delete(KEY); });
    }
  };
})();
