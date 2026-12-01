import skipFormatting from '@vue/eslint-config-prettier/skip-formatting';
import { vueTsConfigs, withVueTs } from '@vue/eslint-config-typescript';
import pluginVue from 'eslint-plugin-vue';

export default withVueTs(
    {
        ignores: ['bootstrap/ssr/**', 'public/**', 'storage/**', 'vendor/**'],
    },
    pluginVue.configs['flat/recommended'],
    vueTsConfigs.recommended,
    // Formatting is Prettier's job; keep ESLint focused on correctness.
    skipFormatting,
);
