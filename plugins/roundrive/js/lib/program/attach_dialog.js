import {
  HTMLBnumModal,
  HTMLBnumSelectList,
  HTMLBnumSelectListItem,
  HTMLBnumSkeleton,
} from '../../../../../skins/mel_elastic/design-system/ds-module-bnum.js';
import { attach_files, get_file_links, list_files } from '../connectors.js';
import { get_file_icon } from './file_icons.js';
import { FolderTree } from './folder_tree.js';
import { format_path } from './folder_name_rules.js';
import { insert_links } from './link_inserter.js';
import {
  ButtonVariation,
  create_button,
  create_button_group,
  create_icon,
  create_title,
} from './ui_builders.js';

/** Nombre de lignes skeleton affichées pendant le chargement d'un dossier. */
const SKELETON_ROWS = 6;

/**
 * Modale « Joindre des fichiers depuis le stockage » : arbre des dossiers à gauche,
 * fichiers du dossier courant à droite.
 *
 * Changer de dossier vide la sélection (une sélection multi-dossiers reste à trancher).
 *
 * @example
 * await new AttachDialog({ root_path: 'Mes fichiers', t }).open();
 */
export class AttachDialog {
  /** @type {Object} */
  #_options;
  /** @type {HTMLBnumModal} */
  #_modal;
  /** @type {FolderTree} */
  #_tree;
  /** @type {HTMLBnumSelectList} */
  #_list;
  /** @type {HTMLElement} */
  #_counter;
  /** @type {HTMLElement} */
  #_link_button;
  /** @type {HTMLElement} */
  #_attach_button;
  /** @type {number} Identifie la dernière demande de fichiers, pour ignorer les réponses obsolètes */
  #_last_request = 0;

  /**
   * @param {Object} options - Options
   * @param {string} options.root_path - Libellé de la racine (« Mes fichiers »)
   * @param {function(string, Object=): string} options.t - Traduction d'une clé du plugin
   */
  constructor(options) {
    this.#_options = options;
    this.#_tree = new FolderTree(
      options.root_path,
      options.t('arialabelfoldertree'),
      (path) => this.#_showFiles(path),
    );
  }

  /**
   * Ouvre la modale et affiche les fichiers de la racine.
   *
   * @returns {Promise<void>}
   */
  async open() {
    const { t, root_path } = this.#_options;

    this.#_modal = document.createElement(HTMLBnumModal.TAG);
    this.#_modal.setAttribute('data-size', 'lg');
    this.#_modal.setAttribute('data-close-label', t('modal_close'));
    this.#_modal.addEventListener('close', () => this.#_modal.remove());

    this.#_modal.append(
      create_title('attach_file', t('attach_title')),
      this.#_buildBody(),
      this.#_buildFooter(),
    );
    document.body.append(this.#_modal);
    this.#_modal.open();

    await this.#_tree.init();
    await this.#_tree.select(root_path);
  }

  /**
   * @returns {HTMLElement} Deux colonnes : arbre et fichiers
   */
  #_buildBody() {
    const { t } = this.#_options;
    const body = document.createElement('div');
    body.slot = 'body';
    body.className = 'roundrive-attach';

    const folders = document.createElement('div');
    folders.className = 'roundrive-attach__folders';
    folders.append(this.#_tree.element);

    this.#_list = document.createElement(HTMLBnumSelectList.TAG);
    this.#_list.setAttribute('multiple', '');
    this.#_list.setAttribute('data-select-all', '');
    this.#_list.setAttribute('data-select-all-label', t('select_all'));
    this.#_list.setAttribute('data-label', t('arialabelfilelist'));
    this.#_list.addEventListener('selection-change', () => this.#_updateSelectionState());

    const empty = document.createElement('span');
    empty.slot = 'empty';
    empty.className = 'roundrive-attach__empty';
    empty.append(create_icon('folder_open'), t('folder_empty'));
    this.#_list.append(empty);

    const files = document.createElement('div');
    files.className = 'roundrive-attach__files';
    files.append(this.#_list);

    body.append(folders, files);

    return body;
  }

  /**
   * @returns {HTMLElement} Compteur à gauche, actions à droite
   */
  #_buildFooter() {
    const { t } = this.#_options;

    this.#_counter = document.createElement('div');
    this.#_counter.className = 'roundrive-attach__counter';
    this.#_counter.setAttribute('role', 'status');
    this.#_counter.setAttribute('aria-live', 'polite');

    const cancel = create_button(t('cancel'), { variation: ButtonVariation.TERTIARY });
    this.#_link_button = create_button(t('linksel'), {
      variation: ButtonVariation.SECONDARY,
      icon: 'link',
      disabled: true,
    });
    this.#_attach_button = create_button(t('attachsel'), { icon: 'attach_file', disabled: true });

    cancel.addEventListener('click', () => this.#_modal.close());
    this.#_link_button.addEventListener('click', () => this.#_insertLinks());
    this.#_attach_button.addEventListener('click', () => this.#_attachFiles());

    const footer = document.createElement('div');
    footer.slot = 'footer';
    footer.className = 'roundrive-attach__footer';
    footer.append(
      this.#_counter,
      create_button_group([cancel, this.#_link_button, this.#_attach_button]),
    );

    this.#_updateSelectionState();

    return footer;
  }

  /**
   * Affiche les fichiers d'un dossier (la sélection précédente est abandonnée).
   *
   * @param {string} path - Chemin complet du dossier
   * @returns {Promise<void>}
   */
  async #_showFiles(path) {
    const request = ++this.#_last_request;

    this.#_showSkeleton(this.#_options.t('loading_files'));
    this.#_updateSelectionState();

    let files = [];
    try {
      files = await list_files(path);
    } catch (error) {
      console.error(`[roundrive] Liste des fichiers de « ${path} » impossible`, error);
    }

    if (request !== this.#_last_request) return;

    this.#_clearSkeleton();

    const header = document.createElement('span');
    header.slot = 'header';
    header.textContent = format_path(path);

    this.#_list.append(header, ...files.map((file) => this.#_buildItem(file)));
    this.#_updateSelectionState();
  }

  /**
   * @param {{key: string, name: string}} file - Fichier
   * @returns {HTMLBnumSelectListItem} Ligne cochable (nom inséré comme texte)
   */
  #_buildItem({ key, name }) {
    return HTMLBnumSelectListItem.Create(name, {
      value: key,
      icon: get_file_icon(name),
    });
  }

  /**
   * Remplace le contenu de la liste par des lignes skeleton le temps du chargement.
   *
   * @param {string} loading_label - Texte annoncé aux technologies d'assistance
   * @returns {void}
   */
  #_showSkeleton(loading_label) {
    this.#_clearList();

    const loading = document.createElement('div');
    loading.className = 'roundrive-attach__loading';
    loading.setAttribute('role', 'status');
    loading.setAttribute('aria-busy', 'true');

    const label = document.createElement('span');
    label.className = 'roundrive-attach__sr-only';
    label.textContent = loading_label;
    loading.append(label);

    for (let i = 0; i < SKELETON_ROWS; i++) {
      const row = HTMLBnumSkeleton.Create('rect');
      row.setAttribute('aria-hidden', 'true');
      loading.append(row);
    }

    this.#_list.after(loading);
    this.#_list.hidden = true;
  }

  /**
   * @returns {void}
   */
  #_clearSkeleton() {
    this.#_list.parentElement.querySelector('.roundrive-attach__loading')?.remove();
    this.#_list.hidden = false;
  }

  /**
   * @returns {void}
   */
  #_clearList() {
    this.#_list.querySelectorAll(HTMLBnumSelectListItem.TAG).forEach((item) => item.remove());
    this.#_list.querySelector(':scope > [slot="header"]')?.remove();
  }

  /**
   * Met à jour le compteur et l'état des boutons d'action.
   *
   * @returns {void}
   */
  #_updateSelectionState() {
    const count = this.#_list.selectedValues.length;

    this.#_counter.textContent = this.#_getCounterText(count);
    this.#_link_button.toggleAttribute('disabled', count === 0);
    this.#_attach_button.toggleAttribute('disabled', count === 0);
  }

  /**
   * @param {number} count - Nombre de fichiers sélectionnés
   * @returns {string} « Aucun fichier sélectionné », « 1 fichier sélectionné » ou « N fichiers sélectionnés »
   */
  #_getCounterText(count) {
    const { t } = this.#_options;

    if (count === 0) return t('files_selected_none');
    if (count === 1) return t('files_selected_one');

    return t('files_selected_many', { n: count });
  }

  /**
   * @returns {void}
   */
  #_attachFiles() {
    const files = [...this.#_list.selectedValues];

    this.#_modal.close();
    attach_files(files);
  }

  /**
   * @returns {Promise<void>}
   */
  async #_insertLinks() {
    const files = [...this.#_list.selectedValues];
    const busy = rcmail.set_busy(true, 'loading');

    try {
      insert_links(await get_file_links(files));
      this.#_modal.close();
    } catch (error) {
      console.error('[roundrive] Insertion des liens impossible', error);
      rcmail.display_message(this.#_options.t('attacherror'), 'error');
    } finally {
      rcmail.set_busy(false, 'loading', busy);
    }
  }
}
