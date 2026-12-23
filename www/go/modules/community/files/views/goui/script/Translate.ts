import {t as translate} from "@intermesh/goui";

/**
 * Translate a text of this module, or else of core. Without the names GOUI uses the module that was registered last, so
 * texts of components that are made later weren't translated.
 */
export const t = (key: string, pkg = "community", module = "files"): string => translate(key, pkg, module);
