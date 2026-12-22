import {t as coreT} from "@intermesh/goui";

/**
 * Translate a text of this module. GOUI's t() uses the module that was loaded or set last, so a menu or window that is
 * made later, like after a click, would look in another module and only find the core translations.
 *
 * @param key The English text
 * @param pkg The package, this module's by default
 * @param module The module, this one by default
 */
export const t = (key: string, pkg = "community", module = "email"): string => coreT(key, pkg, module);
