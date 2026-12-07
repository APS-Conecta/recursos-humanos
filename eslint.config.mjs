import { recommendedJavascript } from '@nextcloud/eslint-config'

// Nextcloud's ESLint config as shipped (rule 13 of «Estándares de código»): its code style, Vue 3, and JavaScript in
// .vue files. The theme check is the shared style check (ci.yml's job style).
export default [
	...recommendedJavascript,
	// aps-common's copy (make aps-sync) and the vendored Dompdf keep their own style.
	{ ignores: ['src/aps/', 'lib/Vendor/'] },
	// Two rules with teeth, named so that no preset change drops them: undeclared identifiers (territorio's "Guardar never
	// submitted the form" lesson) and template tab indentation (recursos-humanos#30).
	{
		files: ['src/**/*.{js,vue}'],
		rules: { 'no-undef': 'error' },
	},
	{
		files: ['src/**/*.vue'],
		rules: { 'vue/html-indent': ['error', 'tab'] },
	},
]
