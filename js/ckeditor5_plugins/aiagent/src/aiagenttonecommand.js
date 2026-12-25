import { Command } from 'ckeditor5/src/core.js';
import { STORAGE_PREFIX } from './const.js';
import { getToneForKey } from './util/tones.js';
export default class AiAgentToneCommand extends Command {
    STORAGE_KEY = 'tone';
    debugMode = false;
    /**
     * @inheritDoc
     */
    constructor(editor) {
        super(editor);
        const config = editor.config.get('aiAgent');
        this.debugMode = !!config?.debugMode;
        // Initialize with the stored tone, else the default tone
        this.value = this.loadToneSelection() || '';
    }
    /**
     * Executes the AI agent tone command, setting the tone value to be used in prompts.
     * When a new tone is selected, it completely replaces any previous tone setting
     * and persists the selection to localStorage.
     *
     * @param options - An object containing the tone value to set.
     */
    async execute({ value, key }) {
        this.value = value;
        this.fire('change:value', { value });
        this.saveToneSelection(key);
    }
    saveToneSelection(toneKey) {
        const key = `${STORAGE_PREFIX}:${this.STORAGE_KEY}`;
        localStorage.setItem(key, toneKey);
    }
    loadToneSelection() {
        const key = `${STORAGE_PREFIX}:${this.STORAGE_KEY}`;
        return getToneForKey(this.editor, localStorage.getItem(key));
    }
}
