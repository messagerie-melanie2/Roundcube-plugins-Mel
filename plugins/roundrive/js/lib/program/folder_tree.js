import {
  HTMLBnumTree,
  HTMLBnumTreeItem,
} from '../../../../../skins/mel_elastic/design-system/ds-module-bnum.js';
import { list_folders } from '../connectors.js';
import { get_folder_name, PATH_SEPARATOR } from './folder_name_rules.js';
import { get_deep_active_element } from './ui_builders.js';

/** Icône des dossiers. */
const FOLDER_ICON = 'folder';

/** Événement émis par un item déplié dont les enfants ne sont pas chargés. */
const EVENT_EXPAND = 'bnum-tree-item:expand';

/** Événement émis quand la sélection de l'arbre change. */
const EVENT_CHANGE = 'bnum-tree:change';

/**
 * Arborescence de dossiers du stockage, à chargement paresseux (`bnum-tree`).
 *
 * L'identifiant de chaque item est le chemin complet du dossier (racine « Mes fichiers » incluse).
 * La sélection est unique ; `on_select` est appelé à chaque changement, y compris
 * programmatique, avec le chemin sélectionné.
 */
export class FolderTree {
  /** @type {string} */
  #_root_path;
  /** @type {HTMLBnumTree} */
  #_tree;
  /** @type {Map<string, HTMLBnumTreeItem>} */
  #_items = new Map();
  /** @type {Map<string, Promise<void>>} */
  #_loads = new Map();
  /** @type {?string} */
  #_selected_path = null;
  /** @type {function(string): void} */
  #_on_select;

  /**
   * @param {string} root_path - Libellé de la racine (« Mes fichiers »)
   * @param {string} aria_label - Nom accessible de l'arbre
   * @param {function(string): void} on_select - Appelé avec le chemin du dossier sélectionné
   */
  constructor(root_path, aria_label, on_select) {
    this.#_root_path = root_path;
    this.#_on_select = on_select;
    this.#_tree = document.createElement(HTMLBnumTree.TAG);
    this.#_tree.setAttribute('aria-label', aria_label);
    this.#_tree.classList.add('roundrive-tree');

    this.#_tree.addEventListener(EVENT_EXPAND, (event) => {
      this.#_load(event.target.itemId);
    });
    this.#_tree.addEventListener(EVENT_CHANGE, (event) => {
      this.#_selected_path = event.detail.id;
      this.#_on_select(event.detail.id);
    });
  }

  /**
   * Élément à insérer dans le document.
   * @returns {HTMLBnumTree}
   */
  get element() {
    return this.#_tree;
  }

  /**
   * Chemin du dossier sélectionné.
   * @returns {?string}
   */
  get selectedPath() {
    return this.#_selected_path;
  }

  /**
   * Crée la racine, charge ses enfants et la déplie.
   * L'arbre doit déjà être dans le document (le design system ne déplie pas un item détaché).
   *
   * @returns {Promise<void>}
   */
  async init() {
    const root = this.#_createItem(this.#_root_path);
    this.#_tree.append(root);

    await this.#_load(this.#_root_path);
    root.expand();
  }

  /**
   * Sélectionne un dossier en dépliant (et chargeant) ses ancêtres.
   * Le focus n'est pas volé à l'élément qui l'a déjà (ex. une tuile de l'accès rapide).
   *
   * @param {string} path - Chemin complet du dossier
   * @returns {Promise<boolean>} `false` si le dossier est introuvable
   */
  async select(path) {
    const item = await this.#_reveal(path);

    if (!item) return false;

    const previous_focus = get_deep_active_element();
    this.#_tree.SelectItem(item);

    if (previous_focus && !this.#_tree.contains(previous_focus)) previous_focus.focus();

    return true;
  }

  /**
   * Ajoute un dossier créé sous son parent, déplie l'arbre jusqu'à lui et le sélectionne.
   *
   * @param {string} parent_path - Chemin du dossier parent
   * @param {string} path - Chemin complet du nouveau dossier
   * @returns {Promise<void>}
   */
  async addFolder(parent_path, path) {
    const parent = await this.#_reveal(parent_path);

    if (!parent || this.#_items.has(path)) return;

    parent.hasChildren = true;
    this.#_tree.AddItem(parent, this.#_createItem(path), { select: true });
  }

  /**
   * Noms des sous-dossiers d'un dossier (charge le dossier si besoin).
   *
   * @param {string} path - Chemin complet du dossier
   * @returns {Promise<Array<string>>} Noms, pour détecter les doublons
   */
  async getChildNames(path) {
    const item = this.#_items.get(path);

    if (!item) return [];

    await this.#_load(path);

    return item.childItems.map((child) => child.label);
  }

  /**
   * Chemins des dossiers connus, dans l'ordre de l'arbre (parents avant enfants).
   *
   * @returns {Array<string>}
   */
  getKnownPaths() {
    const paths = [];
    const visit = (path) => {
      paths.push(path);
      this.#_items.get(path).childItems.forEach((child) => visit(child.itemId));
    };

    visit(this.#_root_path);

    return paths;
  }

  /**
   * @param {string} path - Chemin complet
   * @returns {HTMLBnumTreeItem}
   */
  #_createItem(path) {
    const item = HTMLBnumTreeItem.Create(get_folder_name(path), {
      id: path,
      icon: FOLDER_ICON,
      hasChildren: true,
    });
    this.#_items.set(path, item);

    return item;
  }

  /**
   * Charge les sous-dossiers d'un item une seule fois (les appels concurrents partagent la requête).
   *
   * @param {string} path - Chemin de l'item
   * @returns {Promise<void>}
   */
  #_load(path) {
    if (!this.#_loads.has(path)) this.#_loads.set(path, this.#_fetchChildren(path));

    return this.#_loads.get(path);
  }

  /**
   * @param {string} path - Chemin de l'item
   * @returns {Promise<void>}
   */
  async #_fetchChildren(path) {
    const item = this.#_items.get(path);

    try {
      const paths = await list_folders(path);
      item.setChildren(paths.map((child_path) => this.#_createItem(child_path)));
    } catch (error) {
      console.error(`[roundrive] Chargement des sous-dossiers de « ${path} » impossible`, error);
      this.#_loads.delete(path);
      item.endLoading();
    }
  }

  /**
   * Charge et déplie tous les ancêtres d'un dossier, puis retourne son item.
   *
   * @param {string} path - Chemin complet du dossier
   * @returns {Promise<?HTMLBnumTreeItem>} `null` si le dossier est introuvable
   */
  async #_reveal(path) {
    if (path !== this.#_root_path && !path.startsWith(this.#_root_path + PATH_SEPARATOR)) {
      return null;
    }

    const segments = path.slice(this.#_root_path.length).split(PATH_SEPARATOR).filter(Boolean);
    let current_path = this.#_root_path;

    for (const segment of segments) {
      await this.#_load(current_path);
      this.#_items.get(current_path).expand();

      current_path += PATH_SEPARATOR + segment;
      if (!this.#_items.has(current_path)) return null;
    }

    return this.#_items.get(current_path) ?? null;
  }
}
