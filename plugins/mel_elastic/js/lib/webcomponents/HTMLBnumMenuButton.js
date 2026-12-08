import AHTMLCustomInternalElement from '../../../../mel_metapage/js/lib/html/JsHtml/CustomAttributes/lib/AHTMLCustomInternalElement.js';

/** Événement émis à l'activation d'un `bnum-menu-item` non désactivé. */
export const EVENT_MENU_SELECT = 'bnum-menu-select';

/**
 * TODO(design-system) : composant à intégrer dans design-system-bnum (voir RULES.md),
 * avec `bnum-menu-item`. Retirer ce fichier de mel_elastic une fois intégré.
 *
 * Bouton ouvrant un menu d'actions (pattern ARIA « menu button »). Le déclencheur est un
 * `bnum-button` (variation `tertiary-no-outline`) du design system : son hôte est lui-même `role="button"`, focusable et
 * activable au clavier, les attributs `aria-haspopup`/`aria-expanded` y sont donc posés directement.
 *
 * @structure
 * <bnum-menu-button data-label="Actions">
 *   <bnum-menu-item>…</bnum-menu-item>
 * </bnum-menu-button>
 *
 * @attr {string} data-label - Libellé du bouton.
 * @event bnum-menu-select - Émis (bubbles) à l'activation d'un item ; `detail: { item, command }`.
 *
 * Clavier : Entrée/Espace/↓ ouvre (focus 1er item), ↑ ouvre (focus dernier), ↑/↓/Home/End naviguent,
 * Échap ferme et rend le focus au bouton, Tab ferme.
 *
 * @extends AHTMLCustomInternalElement
 */
export default class HTMLBnumMenuButton extends AHTMLCustomInternalElement {
  static #_count = 0;

  /** @type {HTMLElement} */
  #_trigger;
  /** @type {HTMLElement} */
  #_menu;
  #_on_document_click = (e) => {
    if (!this.contains(e.target)) this.#_close();
  };

  constructor() {
    super();
  }

  /**
   * Construit le bouton et le menu à partir des items enfants.
   *
   * @protected
   */
  _p_main() {
    super._p_main();

    const id = `bnum-menu-${++HTMLBnumMenuButton.#_count}`;

    this.#_menu = document.createElement('div');
    this.#_menu.id = id;
    this.#_menu.className = 'bnum-menu-button__menu';
    this.#_menu.setAttribute('role', 'menu');
    this.#_menu.hidden = true;
    this.#_menu.append(...this.querySelectorAll(':scope > bnum-menu-item'));

    this.#_trigger = document.createElement('bnum-button');
    this.#_trigger.setAttribute('data-variation', 'tertiary-no-outline');
    this.#_trigger.setAttribute('data-icon', 'keyboard_arrow_down');
    this.#_trigger.setAttribute('data-icon-pos', 'right');
    this.#_trigger.setAttribute('aria-haspopup', 'menu');
    this.#_trigger.setAttribute('aria-expanded', 'false');
    this.#_trigger.setAttribute('aria-controls', id);
    this.#_trigger.textContent = this.getAttribute('data-label') ?? '';

    this.#_trigger.addEventListener('click', () => this.#_toggle());
    this.#_trigger.addEventListener('keydown', (e) => this.#_onTriggerKey(e));
    this.#_menu.addEventListener('keydown', (e) => this.#_onMenuKey(e));
    this.#_menu.addEventListener('click', (e) => this.#_onMenuClick(e));

    this.replaceChildren(this.#_trigger, this.#_menu);
  }

  /**
   * Retire l'écouteur global à la destruction.
   */
  destroy() {
    document.removeEventListener('click', this.#_on_document_click);
  }

  /** @returns {HTMLElement[]} Items du menu */
  get #_items() {
    return [...this.#_menu.querySelectorAll('bnum-menu-item')];
  }

  #_toggle() {
    if (this.#_menu.hidden) this.#_open(0);
    else this.#_close();
  }

  /**
   * @param {number} index - Index de l'item à focuser (négatif : depuis la fin)
   */
  #_open(index) {
    this.#_menu.hidden = false;
    this.#_trigger.setAttribute('aria-expanded', 'true');
    document.addEventListener('click', this.#_on_document_click);
    this.#_focus(index);
  }

  /**
   * @param {boolean} [restore_focus=false] - Redonne le focus au bouton
   */
  #_close(restore_focus = false) {
    if (this.#_menu.hidden) return;

    this.#_menu.hidden = true;
    this.#_trigger.setAttribute('aria-expanded', 'false');
    document.removeEventListener('click', this.#_on_document_click);
    if (restore_focus) this.#_trigger.focus();
  }

  /**
   * Donne le focus à un item (tabindex roulant).
   *
   * @param {number} index - Index, négatif pour partir de la fin
   */
  #_focus(index) {
    const items = this.#_items;
    if (items.length === 0) return;

    const target = items.at(((index % items.length) + items.length) % items.length);
    items.forEach((item) => item.setAttribute('tabindex', item === target ? '0' : '-1'));
    target.focus();
  }

  #_onTriggerKey(e) {
    if (e.key === 'ArrowDown') this.#_open(0);
    else if (e.key === 'ArrowUp') this.#_open(-1);
    else return;

    e.preventDefault();
  }

  #_onMenuKey(e) {
    const items = this.#_items;
    const current = items.indexOf(document.activeElement);

    switch (e.key) {
      case 'ArrowDown':
        this.#_focus(current + 1);
        break;
      case 'ArrowUp':
        this.#_focus(current - 1);
        break;
      case 'Home':
        this.#_focus(0);
        break;
      case 'End':
        this.#_focus(-1);
        break;
      case 'Enter':
      case ' ':
        this.#_select(items[current]);
        break;
      case 'Escape':
        this.#_close(true);
        break;
      case 'Tab':
        this.#_close();
        return;
      default:
        return;
    }

    e.preventDefault();
  }

  #_onMenuClick(e) {
    this.#_select(e.target.closest('bnum-menu-item'));
  }

  /**
   * Active un item : ferme le menu puis émet {@link EVENT_MENU_SELECT}.
   *
   * @param {?HTMLElement} item - Item activé
   */
  #_select(item) {
    if (!item || item.getAttribute('aria-disabled') === 'true') return;

    this.#_close(true);
    this.dispatchEvent(
      new CustomEvent(EVENT_MENU_SELECT, {
        bubbles: true,
        detail: { item, command: item.getAttribute('data-command') },
      }),
    );
  }

  /**
   * Nom de la balise.
   *
   * @type {string}
   * @readonly
   * @static
   */
  static get TAG() {
    return 'bnum-menu-button';
  }
}

HTMLBnumMenuButton.TryDefine(HTMLBnumMenuButton.TAG, HTMLBnumMenuButton);
