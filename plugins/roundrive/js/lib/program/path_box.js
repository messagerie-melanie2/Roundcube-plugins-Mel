import { format_path } from './folder_name_rules.js';

/**
 * Encart « libellé + chemin » (Destination, Sera créé dans), à fond alternatif.
 *
 * Le chemin est inséré en texte (jamais en HTML) : les noms de dossiers sont libres.
 */
export class PathBox {
  /** @type {HTMLDivElement} */
  #_element;
  /** @type {HTMLElement} */
  #_value;

  /**
   * @param {string} label - Libellé de l'encart (« Destination »)
   */
  constructor(label) {
    const label_node = document.createElement('span');
    label_node.className = 'roundrive-path-box__label';
    label_node.textContent = label;

    this.#_value = document.createElement('strong');
    this.#_value.className = 'roundrive-path-box__value';

    this.#_element = document.createElement('div');
    this.#_element.className = 'roundrive-path-box';
    // Annonce aux lecteurs d'écran le changement de destination (RGAA 7.3 : messages de statut)
    this.#_element.setAttribute('role', 'status');
    this.#_element.append(label_node, this.#_value);
  }

  /**
   * Élément à insérer dans le document.
   * @returns {HTMLDivElement}
   */
  get element() {
    return this.#_element;
  }

  /**
   * Met à jour le chemin affiché.
   *
   * @param {string} path - Chemin complet (segments séparés par « / »)
   * @returns {void}
   */
  setPath(path) {
    this.#_value.textContent = format_path(path);
  }
}
