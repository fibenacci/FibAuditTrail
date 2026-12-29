import js from '@eslint/js';
import globals from 'globals';

export default [
    { ignores: ['src/Resources/public/**', 'vendor/**'] },
    js.configs.recommended,
    {
        files: ['src/Resources/app/administration/**/*.js'],
        languageOptions: { globals: { ...globals.browser, Shopware: 'readonly' } },
    },
    {
        files: ['tests/Administration/**/*.mjs', 'eslint.config.mjs'],
        languageOptions: { globals: globals.node },
    },
];
