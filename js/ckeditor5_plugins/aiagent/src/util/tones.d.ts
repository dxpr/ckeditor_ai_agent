import type { Editor } from 'ckeditor5/src/core.js';
export interface ToneItem {
    label: string;
    key: string;
    tone: string;
    tid?: number;
}
/**
 * Returns the tone of voice menu: the "Default tone" entry, followed by the
 * configured tones or, without `tonesDropdown`, the built-in tones.
 *
 * When `defaultToneOfVoice` names one of these tones by key or term ID, the
 * "Default tone" entry carries that tone and shows its name.
 *
 * @param editor - The editor instance.
 * @returns The tone menu items, "Default tone" first.
 */
export declare function getAvailableTones(editor: Editor): Array<ToneItem>;
/**
 * Returns the tone text for a stored tone key; no key means "Default tone".
 *
 * @param editor - The editor instance.
 * @param storedKey - The key saved when the user picked a tone, if any.
 * @returns The tone text, empty for the plain "Default tone", or null for an unknown key.
 */
export declare function getToneForKey(editor: Editor, storedKey: string | null): string | null;
