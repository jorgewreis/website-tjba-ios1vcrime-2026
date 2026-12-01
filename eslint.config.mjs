const files = [
  "public/assets/js/dashboard-2.js",
  "public/assets/js/modules/audiencias/atas-list.js",
  "public/assets/js/modules/datajud/cnj.js",
  "public/assets/js/modules/datajud/datajud-cycle-helper.js",
  "public/assets/js/shared/cartorio-alocacao-direcionada-edit.js",
  "public/assets/js/shared/consulta-partes-edit.js",
  "public/assets/js/shared/processos-edit.js",
];

export default [
  {
    files,
    languageOptions: {
      ecmaVersion: 2022,
      sourceType: "script",
    },
    rules: {
      "no-redeclare": "error",
      "no-unused-vars": ["error", { args: "none", caughtErrors: "none", varsIgnorePattern: "^_" }],
    },
  },
];
