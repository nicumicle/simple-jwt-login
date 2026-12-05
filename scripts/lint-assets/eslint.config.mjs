import globals from 'globals';

// Real bugs only (undefined/unused variables, unreachable code...), no style rules.
export default [
    {
        files: ['**/*.js'],
        languageOptions: {
            ecmaVersion: 'latest',
            sourceType: 'script',
            globals: { ...globals.browser, ...globals.jquery, wp: 'readonly', ajaxurl: 'readonly' },
        },
        rules: {
            'no-undef': 'error',
            'no-unused-vars': ['warn', { vars: 'local', caughtErrors: 'none' }],
            'no-unreachable': 'error',
            'no-dupe-keys': 'error',
            'no-redeclare': 'error',
            'eqeqeq': 'warn',
        },
    },
];
