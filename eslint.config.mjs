import vue from 'eslint-plugin-vue';
import ts from '@typescript-eslint/parser';
export default [
    {
        ignores: [
            'resources/js/routes/**',
            'resources/js/actions/**',
            'resources/js/wayfinder/**',
            'resources/js/pages/Welcome.vue',
            'public/**',
            'vendor/**',
        ],
    },
    ...vue.configs['flat/essential'],
    {
        files: ['**/*.vue'],
        languageOptions: { parserOptions: { parser: ts } },
        rules: { 'vue/multi-word-component-names': 'off' },
    },
    {
        files: ['**/*.ts'],
        languageOptions: { parser: ts },
        rules: {
            'no-debugger': 'error',
            'no-duplicate-imports': [
                'error',
                { allowSeparateTypeImports: true },
            ],
            'no-constant-condition': 'error',
        },
    },
];
