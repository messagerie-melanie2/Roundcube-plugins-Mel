(() => {
  const BASE_PATH = '/js/lib/';
  const SCRIPT_VERSION_META = 'meta[name="bnum-script-version"]';
  const UNLOAD_TIME_MS = 60 * 5 * 1000;

  let actions = {};
  let modules = {};
  let timeouts = {};
  let promises = {};

  function getKey(plugin, name, extra = EMPTY_STRING) {
    return plugin + '/' + name + (BASE_PATH === extra ? EMPTY_STRING : extra);
  }

  /**
   * Retourne la version des scripts, telle que le serveur (plugin bnum) l'a posée dans la page.
   *
   * Elle est lue dans une balise `<meta>` et non dans `rcmail.env` : les pages « framed » de
   * Roundcube n'émettent pas leur propre `env`. Aucune constante n'est remplacée au build : la
   * seule source est `Version::BUILD`, la même que celle de l'import map et des balises PHP.
   *
   * @returns {string} Version, ou chaîne vide si la page ne la fournit pas
   */
  function get_script_version() {
    return document.querySelector(SCRIPT_VERSION_META)?.content ?? EMPTY_STRING;
  }

  /**
   * Retourne la query de version à ajouter à l'URL d'un module.
   *
   * Quand une import map est présente (plugin bnum, tous les plugins y sont déclarés), elle ajoute
   * elle-même la version : ajouter `?v=` ici créerait une seconde URL, donc une seconde instance
   * du module. Sans import map (navigateur ancien), on garde `?v=` pour l'invalidation du cache.
   *
   * @returns {string} Query de version, ou chaîne vide si l'import map s'en charge ou si la version est inconnue
   */
  function get_version_query() {
    if (document.querySelector('script[type="importmap"]')) return EMPTY_STRING;

    const version = get_script_version();

    return version === EMPTY_STRING ? EMPTY_STRING : `?v=${version}`;
  }

  function add_js_to_name(name) {
    if (!name.includes('.js')) name += '.js';

    return name;
  }

  async function loadJsModule(plugin, name, path = BASE_PATH) {
    name = add_js_to_name(name);

    const key = getKey(plugin, name, path);
    if (!modules[key]) {
      console.info('Load module', key);
      try {
        modules[key] = await import(
          `../../../${plugin}${path}${name}${get_version_query()}`
        );
      } catch (error) {
        console.error(
          `###[loadJsModule]Impossible de charger le module ${key}`,
          error,
        );
        throw error;
      }
    }

    if (!!timeouts[key] && !!timeouts[key]) clearTimeout(timeouts[key]);

    timeouts[key] = setTimeout(
      (key) => {
        unloadModuleFromKey(key);
      },
      UNLOAD_TIME_MS,
      key,
    );
    return modules[key];
  }

  function unloadModule(plugin, name, path) {
    name = add_js_to_name(name);
    unloadModuleFromKey(getKey(plugin, name, path));
  }

  function unloadModuleFromKey(key) {
    if (modules[key]) {
      console.info('unload module : ', key);
      if (timeouts[key]) {
        clearTimeout(timeouts[key]);
        timeouts[key] = null;
      }
      modules[key] = null;
      delete promises[key];
    }
  }

  async function runModule(
    plugin,
    name = 'main',
    path = BASE_PATH,
    save_in_memory = false,
  ) {
    name = add_js_to_name(name);
    const key = getKey(plugin, name, path);
    promises[key] = loadJsModule(plugin, name, path);
    const module = getMainModule(await promises[key]);

    if (save_in_memory) actions[key] = module;

    return module;
  }

  async function loadAction(
    plugin,
    name = 'main',
    path = BASE_PATH,
    waiting = 5,
  ) {
    name = add_js_to_name(name);
    const key = getKey(plugin, name, path);

    if (!actions[key]) {
      const Wait = (await loadJsModule('mel_metapage', 'mel_promise'))
        .WaitSomething;

      await new Wait(() => !!actions[key], waiting);
    }

    return actions[key];
  }

  async function await_modules() {
    let waintings = [];

    const keys = Object.keys(promises);
    for (let index = 0, len = keys.length; index < len; ++index) {
      const key = keys[index];
      waintings.push(promises[key]);
    }

    await Promise.allSettled(waintings);
  }

  function getMainModule(modules) {
    if (modules['main']) return new modules['main']();
    else {
      for (const key in modules) {
        if (Object.hasOwnProperty.call(modules, key)) {
          return new modules[key]();
        }
      }
    }

    return null;
  }

  async function load_js_page(
    name,
    { plugin = 'mel_metapage', skin = window?.rcmail?.env?.skin ?? '' },
  ) {
    var { JsHtml } = await loadJsModule(
      'mel_metapage',
      'JsHtml.js',
      '/js/lib/html/JsHtml/',
    );

    return await JsHtml.load_page(name, plugin, skin);
  }

  window.loadJsModule = loadJsModule;
  window.unloadModule = unloadModule;
  window.runModule = runModule;
  window.awaitModules = await_modules;
  window.loadAction = loadAction;
  window.loadJsPage = load_js_page;

  Object.defineProperties(window, {
    scriptVersion: {
      get: function () {
        return get_script_version();
      },
      configurable: false,
    },
    jsModulesBasePath: {
      get: function () {
        return BASE_PATH;
      },
      configurable: false,
    },
  });
})();
