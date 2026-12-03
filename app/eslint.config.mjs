import js from '@eslint/js';
import globals from 'globals';

// Воркер розбитий на модулі — лінтер ловить забуті імпорти (no-undef) і
// мертвий код (no-unused-vars), яких node --check не бачить.
export default [
  { ignores: ['node_modules/**', 'downloads/**'] },
  js.configs.recommended,
  {
    files: ['**/*.mjs'],
    languageOptions: {
      ecmaVersion: 'latest',
      sourceType: 'module',
      globals: { ...globals.node, ...globals.browser },
    },
    rules: {
      'no-unused-vars': ['error', { args: 'none', varsIgnorePattern: '^_', caughtErrorsIgnorePattern: '^_' }],
      'no-empty': ['error', { allowEmptyCatch: true }],
    },
  },
];
