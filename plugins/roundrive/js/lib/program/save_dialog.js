import {
  HTMLBnumDisclosure,
  HTMLBnumInputText,
  HTMLBnumModal,
  HTMLBnumRadioGroup,
  HTMLBnumRadioTile,
  HTMLBnumSelect,
} from '../../../../../skins/mel_elastic/design-system/ds-module-bnum.js';
import { create_folder, get_quick_access, save_attachments } from '../connectors.js';
import { FolderTree } from './folder_tree.js';
import {
  format_path,
  join_path,
  NameError,
  PATH_SEPARATOR,
  validate_folder_name,
} from './folder_name_rules.js';
import { PathBox } from './path_box.js';
import {
  AlertType,
  ButtonVariation,
  create_alert,
  create_button,
  create_button_group,
  create_icon,
  create_title,
} from './ui_builders.js';

/** Écrans de la modale. */
const Screen = Object.freeze({ SAVE: 'save', CREATE: 'create' });

/** Variante de badge selon le type d'entrée de l'accès rapide. */
const BADGE_VARIATIONS = Object.freeze({ recent: 'info', frequent: 'neutral' });

/**
 * Modale « Enregistrer dans le stockage » avec son écran interne « Créer un dossier ».
 *
 * Les deux écrans partagent la même `bnum-modal` : aucune seconde modale n'est empilée.
 * Fermer (bouton ou Échap) sur l'écran « Créer un dossier » revient à l'écran « Enregistrer ».
 *
 * @example
 * await new SaveDialog({ root_path: 'Mes fichiers', t, attachment_id: '2' }).open();
 */
export class SaveDialog {
  /** @type {Object} */
  #_options;
  /** @type {HTMLBnumModal} */
  #_modal;
  /** @type {FolderTree} */
  #_tree;
  /** @type {Screen} */
  #_screen = Screen.SAVE;
  /** @type {string} */
  #_selected_path;
  /** @type {boolean} */
  #_done = false;
  /** @type {?Array<HTMLElement>} Éléments de l'écran « Enregistrer », conservés pendant la création */
  #_save_nodes = null;
  /** @type {?HTMLBnumRadioGroup} */
  #_tiles = null;
  /** @type {?PathBox} */
  #_destination = null;
  /** @type {?HTMLElement} */
  #_message_holder = null;
  /** @type {?HTMLBnumDisclosure} */
  #_disclosure = null;

  /**
   * @param {Object} options - Options
   * @param {string} options.root_path - Libellé de la racine (« Mes fichiers »)
   * @param {function(string, Object=): string} options.t - Traduction d'une clé du plugin
   * @param {string} [options.attachment_id] - Pièce jointe unique (toutes si absent)
   * @param {string} [options.default_folder] - Dossier à présélectionner
   * @param {function(string): void} [options.on_select] - Remplace l'enregistrement natif
   * @param {function(): void} [options.on_cancel] - Appelé si l'utilisateur annule
   * @param {string} [options.title] - Remplace le titre par défaut
   * @param {string} [options.help] - Remplace le sous-titre par défaut
   */
  constructor(options) {
    this.#_options = options;
    this.#_selected_path = options.root_path;
    this.#_tree = new FolderTree(
      options.root_path,
      options.t('arialabelfoldertree'),
      (path) => this.#_onFolderSelected(path),
    );
  }

  /**
   * Ouvre la modale (l'accès rapide et l'arbre se chargent en parallèle).
   *
   * @returns {Promise<void>}
   */
  async open() {
    const quick_access = await get_quick_access();

    this.#_modal = document.createElement(HTMLBnumModal.TAG);
    this.#_modal.setAttribute('data-close-label', this.#_options.t('modal_close'));
    this.#_modal.addEventListener('close', () => this.#_onModalClosed());

    this.#_save_nodes = this.#_buildSaveScreen(quick_access);
    this.#_modal.append(...this.#_save_nodes);
    document.body.append(this.#_modal);
    this.#_modal.open();

    await this.#_tree.init();
    await this.#_selectInitialFolder(quick_access);
  }

  //#region Écran « Enregistrer »

  /**
   * @param {Array<{path: string, label: string, badge: string}>} quick_access - Accès rapide
   * @returns {Array<HTMLElement>} Titre, corps et pied de l'écran
   */
  #_buildSaveScreen(quick_access) {
    const { t, attachment_id } = this.#_options;
    const title = create_title(
      'arrow_forward',
      this.#_options.title ?? t(attachment_id ? 'save_title_one' : 'save_title_all'),
    );

    const body = document.createElement('div');
    body.slot = 'body';

    const help = document.createElement('p');
    help.textContent = this.#_options.help ?? t('save_help');

    this.#_message_holder = document.createElement('div');
    this.#_message_holder.tabIndex = -1;

    this.#_destination = new PathBox(t('destination'));
    this.#_destination.setPath(this.#_selected_path);

    // L'encart « Destination » reste visible quand l'arbre est déplié (il serait sinon sous la zone de défilement)
    body.append(help, this.#_message_holder);
    if (quick_access.length > 0) body.append(this.#_buildQuickAccess(quick_access));
    body.append(this.#_destination.element, this.#_buildFolderBrowser(quick_access.length === 0));

    return [title, body, this.#_buildSaveFooter()];
  }

  /**
   * Groupe de tuiles : le dossier le plus récent (coché), puis les plus fréquents.
   *
   * @param {Array<{path: string, label: string, badge: string}>} quick_access - Accès rapide
   * @returns {HTMLBnumRadioGroup}
   */
  #_buildQuickAccess(quick_access) {
    const { t } = this.#_options;
    const group = document.createElement(HTMLBnumRadioGroup.TAG);
    group.setAttribute('name', 'roundrive-quick-access');

    const legend = document.createElement('span');
    legend.slot = 'legend';
    legend.className = 'roundrive-legend';
    legend.append(create_icon('bolt'), t('quick_access'));
    group.append(legend);

    for (const entry of quick_access) {
      const tile = document.createElement(HTMLBnumRadioTile.TAG);
      tile.setAttribute('value', entry.path);
      tile.setAttribute('data-badge', t(`quick_access_${entry.badge}`));
      tile.setAttribute('data-badge-variant', BADGE_VARIATIONS[entry.badge]);
      tile.append(entry.label);

      const hint = document.createElement('span');
      hint.slot = 'hint';
      hint.textContent = format_path(entry.path);
      tile.append(hint);

      group.append(tile);
    }

    group.addEventListener('change', () => this.#_tree.select(group.value));
    this.#_tiles = group;

    return group;
  }

  /**
   * Section repliable : arbre « Mes fichiers » et bouton « Créer un dossier ».
   *
   * @param {boolean} open - Dépliée d'office (aucun accès rapide à proposer)
   * @returns {HTMLBnumDisclosure}
   */
  #_buildFolderBrowser(open) {
    const { t } = this.#_options;
    const content = document.createElement('div');

    const create_button_node = create_button(t('create_folder'), {
      variation: ButtonVariation.LINK,
      icon: 'add',
    });
    create_button_node.addEventListener('click', () => this.#_showCreateScreen());

    content.append(this.#_tree.element, create_button_node);
    this.#_disclosure = HTMLBnumDisclosure.Create(t('choose_other_folder'), content, open);

    return this.#_disclosure;
  }

  /**
   * @returns {HTMLElement} Pied de l'écran « Enregistrer »
   */
  #_buildSaveFooter() {
    const { t } = this.#_options;
    const cancel = create_button(t('cancel'), { variation: ButtonVariation.SECONDARY });
    const save = create_button(t('save'), { icon: 'save' });

    cancel.addEventListener('click', () => this.#_modal.close());
    save.addEventListener('click', () => this.#_confirm());

    const footer = create_button_group([cancel, save]);
    footer.slot = 'footer';

    return footer;
  }

  /**
   * Présélectionne le dossier demandé, sinon le plus récent, sinon la racine.
   *
   * @param {Array<{path: string}>} quick_access - Accès rapide
   * @returns {Promise<void>}
   */
  async #_selectInitialFolder(quick_access) {
    const { default_folder, root_path } = this.#_options;
    const candidates = [
      default_folder ? this.#_absolutePath(default_folder) : null,
      quick_access[0]?.path,
      root_path,
    ].filter(Boolean);

    for (const path of candidates) {
      if (await this.#_tree.select(path)) return;
    }
  }

  /**
   * @param {string} folder - Dossier avec ou sans la racine
   * @returns {string} Chemin complet
   */
  #_absolutePath(folder) {
    const { root_path } = this.#_options;
    const trimmed = folder.replace(/^\/+|\/+$/g, '');

    return trimmed === root_path || trimmed.startsWith(root_path + PATH_SEPARATOR)
      ? trimmed
      : join_path(root_path, trimmed);
  }

  /**
   * Sélection unique et partagée : l'arbre fait foi, les tuiles et l'encart suivent.
   *
   * @param {string} path - Dossier sélectionné
   * @returns {void}
   */
  #_onFolderSelected(path) {
    this.#_selected_path = path;
    this.#_destination?.setPath(path);

    if (!this.#_tiles) return;

    for (const radio of this.#_tiles.radios) radio.checked = radio.value === path;
  }

  /**
   * Valide le choix : callback appelant, sinon enregistrement des pièces jointes.
   *
   * @returns {void}
   */
  #_confirm() {
    const { on_select, attachment_id } = this.#_options;
    const dest = this.#_selected_path;

    this.#_done = true;
    this.#_modal.close();

    if (typeof on_select === 'function') on_select(dest);
    else save_attachments({ dest, id: attachment_id });
  }

  //#endregion Écran « Enregistrer »

  //#region Écran « Créer un dossier »

  /**
   * Remplace le contenu de la modale par le formulaire de création.
   *
   * @returns {void}
   */
  #_showCreateScreen() {
    this.#_screen = Screen.CREATE;
    const { title } = this.#_render(...this.#_buildCreateScreen());

    title.focus();
  }

  /**
   * @returns {Array<HTMLElement>} Titre, corps et pied de l'écran de création
   */
  #_buildCreateScreen() {
    const { t } = this.#_options;
    const title = create_title('create_new_folder', t('create_folder'));

    const name_input = document.createElement(HTMLBnumInputText.TAG);
    name_input.setAttribute('label', t('folder_name'));
    name_input.setAttribute('hint', t('folder_name_hint'));
    name_input.setAttribute('required', '');

    const location_select = HTMLBnumSelect.Create({
      label: t('location'),
      options: this.#_tree
        .getKnownPaths()
        .map((path) => this.#_buildLocationOption(path, path === this.#_selected_path)),
    });

    const preview = new PathBox(t('will_be_created_in'));
    preview.setPath(this.#_selected_path);

    const body = document.createElement('div');
    body.slot = 'body';
    body.append(name_input, location_select, preview.element);

    const back = create_button(t('modal_back'), {
      variation: ButtonVariation.SECONDARY,
      icon: 'arrow_back',
    });
    const create = create_button(t('create'), { icon: 'add', disabled: true });
    const footer = create_button_group([back, create]);
    footer.slot = 'footer';

    back.addEventListener('click', () => this.#_showSaveScreen());
    this.#_wireCreateForm({ name_input, location_select, preview, create });

    return [title, body, footer];
  }

  /**
   * La sélection initiale passe par l'option : `bnum-select.value` n'est utilisable qu'une fois
   * le composant inséré dans le document.
   *
   * @param {string} path - Chemin complet du dossier
   * @param {boolean} selected - Option sélectionnée à l'ouverture
   * @returns {HTMLOptionElement} Option affichant le chemin complet
   */
  #_buildLocationOption(path, selected) {
    const option = document.createElement('option');
    option.value = path;
    option.selected = selected;
    option.textContent = format_path(path);

    return option;
  }

  /**
   * Validation en direct, aperçu du chemin final et création.
   *
   * @param {Object} parts - Éléments du formulaire
   * @returns {void}
   */
  #_wireCreateForm({ name_input, location_select, preview, create }) {
    const { t } = this.#_options;
    let last_check = 0;

    const refresh = async () => {
      const check = ++last_check;
      const name = (name_input.value ?? '').trim();
      const parent = location_select.value;
      const siblings = await this.#_tree.getChildNames(parent);

      if (check !== last_check) return;

      const code = validate_folder_name(name, siblings);

      preview.setPath(name === '' ? parent : join_path(parent, name));
      this.#_setInputError(name_input, code && code !== NameError.EMPTY ? t(`folder_error_${code}`) : null);
      create.toggleAttribute('disabled', code !== null);
    };

    name_input.addEventListener('input', refresh);
    location_select.addEventListener('change', refresh);

    create.addEventListener('click', async () => {
      create.setAttribute('disabled', '');
      await this.#_createFolder(name_input, location_select.value, (name_input.value ?? '').trim());
      refresh();
    });
  }

  /**
   * Crée le dossier ; en cas d'échec on reste sur le formulaire avec l'erreur du serveur.
   *
   * @param {HTMLBnumInputText} name_input - Champ du nom
   * @param {string} parent - Chemin du dossier parent
   * @param {string} name - Nom du dossier
   * @returns {Promise<void>}
   */
  async #_createFolder(name_input, parent, name) {
    const { t } = this.#_options;
    const response = await create_folder(join_path(parent, name));

    if (response.status !== 'OK') {
      this.#_setInputError(name_input, response.message ?? t('folder_error_server'));
      return;
    }

    await this.#_tree.addFolder(parent, response.path ?? join_path(parent, name));
    this.#_showSaveScreen(this.#_buildSuccessMessage(name));
  }

  /**
   * Message « Dossier **nom** créé et sélectionné. » (nom en gras, inséré comme texte).
   *
   * @param {string} name - Nom du dossier créé
   * @returns {Array<Node|string>} Contenu du message
   */
  #_buildSuccessMessage(name) {
    const marker = '\u0000';
    const [before, after] = this.#_options.t('folder_created_selected', { name: marker }).split(marker);
    const strong = document.createElement('strong');
    strong.textContent = name;

    return [before, strong, after];
  }

  /**
   * @param {HTMLBnumInputText} input - Champ texte
   * @param {?string} message - Message d'erreur, `null` pour l'effacer
   * @returns {void}
   */
  #_setInputError(input, message) {
    if (message) {
      input.setErrorState(message);
      return;
    }

    input.removeAttribute('state');
    input.querySelector(':scope > [slot="error"]')?.remove();
  }

  //#endregion Écran « Créer un dossier »

  /**
   * Revient à l'écran « Enregistrer » (sans rien modifier), avec un message de succès optionnel.
   *
   * @param {?Array<Node|string>} [success_message=null] - Contenu du message de succès
   * @returns {void}
   */
  #_showSaveScreen(success_message = null) {
    this.#_screen = Screen.SAVE;
    const { title } = this.#_render(...this.#_save_nodes);

    this.#_message_holder.replaceChildren();

    if (success_message) {
      this.#_message_holder.append(create_alert(AlertType.SUCCESS, success_message));
      this.#_disclosure.open = true;
      this.#_message_holder.focus();
      return;
    }

    title.focus();
  }

  /**
   * Remplace titre, corps et pied de la modale.
   *
   * @param {HTMLElement} title - Titre
   * @param {HTMLElement} body - Corps
   * @param {HTMLElement} footer - Pied
   * @returns {{title: HTMLElement}} Titre, pour y placer le focus
   */
  #_render(title, body, footer) {
    this.#_modal.replaceChildren(title, body, footer);

    return { title };
  }

  /**
   * Fermeture de la modale. Sur l'écran de création, Fermer et Échap ramènent à « Enregistrer ».
   *
   * @returns {void}
   */
  #_onModalClosed() {
    if (this.#_screen === Screen.CREATE && !this.#_done) {
      this.#_showSaveScreen();
      this.#_modal.open();
      return;
    }

    this.#_modal.remove();

    if (!this.#_done) this.#_options.on_cancel?.();
  }
}
