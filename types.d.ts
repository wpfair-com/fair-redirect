// Style imports for the typecheck; wp-build bundles SCSS and CSS itself.
declare module '*.scss';
declare module '*.css';
// Text files read as strings in tests (Vite `?raw`).
declare module '*?raw' {
	const text: string;
	export default text;
}
