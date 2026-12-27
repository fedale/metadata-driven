import { register } from 'node:module';

/*
 * The packages of importmap.php for the tests run by node (ViewEditorModelsTest): those downloaded in
 * assets/vendor, as the browser gets them.
 */
const source = `
export function resolve(name, context, next) {
    return 'yaml' === name ? { url: ${JSON.stringify(new URL('../../assets/vendor/yaml/yaml.index.js', import.meta.url).href)}, format: 'module', shortCircuit: true } : next(name, context);
}
export async function load(url, context, next) {
    // There is no package.json: the scripts of assets/ are modules.
    return next(url, url.includes('/assets/') ? { ...context, format: 'module' } : context);
}`;
register(`data:text/javascript,${encodeURIComponent(source)}`);
