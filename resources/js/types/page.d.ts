/*
 * Types for the scripts of a page (jsconfig.json). Only the type check and
 * editors read this file; it is never served.
 */

/** What the server says to the scripts in #inferno-config (ShareViewData). In a frame on another website only the first four. */
interface PageSettings {
  locale?: string;
  timezone?: string;
  /** Whether times are shown in the browser's zone. */
  followsBrowser?: boolean;
  phrases?: Record<string, string>;
  /** The member's id, null for guests. */
  user?: number | null;
  /** Addresses; null for what this visitor may not use. */
  routes?: {
    preview: string;
    upload: string;
    mentions: string | null;
    tags: string | null;
    alertsPopup: string;
    badges: string;
    linkCards: string;
    emoji: string;
    draft: string;
    timezone: string | null;
    serviceWorker: string;
    /** Asks for the background tasks, where they are due and the server cannot run them on its own. */
    tasks: string | null;
  };
  icons?: string;
  pollSeconds?: number;
  maxImageSide?: number;
  maxMessage?: number;
}

/** Elements that carry the object that looks after them. */
interface HTMLElement {
  editor?: import('../../../public/assets/js/modules/editor.js').Editor;
  memberSuggest?: import('../../../public/assets/js/modules/suggest.js').MemberSuggest;
  /** The button a popover was opened with, where it is opened from a script. */
  _invoker?: HTMLElement;
}

interface DocumentEventMap {
  /** The number of unread conversations changed. */
  'inferno:unread': CustomEvent<{ conversations: number }>;
}

/** Trusted Types, which the DOM library does not know yet. It takes strings where the browser wants these, so they count as strings. */
interface Window {
  readonly trustedTypes?: {
    createPolicy(name: string, rules: { createHTML(markup: string): string; createScriptURL(url: string): string }): {
      createHTML(markup: string): string;
      createScriptURL(url: string): string;
    };
  };
}

interface Navigator {
  /** Only some browsers say whether to save data. */
  readonly connection?: { readonly saveData?: boolean };
}

/*
 * What a selector finds, by the tag it ends with: 'form[data-x] > input' is an
 * HTMLInputElement. Where the script needs more than HTMLElement, the selector
 * names the tag. Selectors without one count as HTMLElement, since the board's
 * templates put no classes or data attributes that scripts look for on others.
 */
type SelectorSpace = ' ' | '>' | '+' | '~' | '\n';
type WithoutBrackets<S extends string> = S extends `${infer Before}[${string}]${infer After}` ? WithoutBrackets<`${Before}${After}`> : S;
type WithoutParentheses<S extends string> = S extends `${infer Before}(${string})${infer After}` ? WithoutParentheses<`${Before}${After}`> : S;
type LastPart<S extends string> = S extends `${string}${SelectorSpace}${infer Rest}` ? LastPart<Rest> : S;
type TagOf<S extends string> = S extends `${infer Tag}${'.' | '#' | ':'}${string}` ? TagOf<Tag> : S;
type ElementOfTag<Tag extends string> = Tag extends keyof HTMLElementTagNameMap ? HTMLElementTagNameMap[Tag]
  : Tag extends keyof SVGElementTagNameMap ? SVGElementTagNameMap[Tag] : HTMLElement;
type ElementOfPart<S extends string> = S extends `${infer First},${infer Rest}` ? ElementOfPart<First> | ElementOfPart<Rest> : ElementOfTag<TagOf<LastPart<TrimEnd<S>>>>;
type TrimEnd<S extends string> = S extends `${infer Rest}${' ' | '\n'}` ? TrimEnd<Rest> : S;
type ElementOf<S extends string> = ElementOfPart<WithoutParentheses<WithoutBrackets<S>>>;

interface ParentNode {
  querySelector<S extends string>(selectors: S): ElementOf<S> | null;
  querySelectorAll<S extends string>(selectors: S): NodeListOf<ElementOf<S>>;
}

interface Element {
  closest<S extends string>(selectors: S): ElementOf<S> | null;
}
