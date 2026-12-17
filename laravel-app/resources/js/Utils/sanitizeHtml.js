/**
 * Strip dangerous tags, event handlers, and javascript: URLs before rendering HTML.
 */
export function sanitizeHtml(html) {
    if (html == null) return '';
    const str = String(html);

    if (typeof window !== 'undefined' && typeof DOMParser !== 'undefined') {
        const doc = new DOMParser().parseFromString(str, 'text/html');
        const blockedTags = ['script', 'iframe', 'object', 'embed', 'form', 'link', 'meta', 'style', 'base'];
        blockedTags.forEach((tag) => {
            doc.querySelectorAll(tag).forEach((el) => el.remove());
        });

        doc.body.querySelectorAll('*').forEach((el) => {
            for (const attr of Array.from(el.attributes)) {
                const name = attr.name.toLowerCase();
                const val = attr.value.trim().toLowerCase();
                if (name.startsWith('on') || ((name === 'href' || name === 'src' || name === 'xlink:href') && val.startsWith('javascript:'))) {
                    el.removeAttribute(attr.name);
                }
            }
        });

        return doc.body.innerHTML;
    }

    return str
        .replace(/<script[\s\S]*?>[\s\S]*?<\/script>/gi, '')
        .replace(/\son\w+\s*=\s*(['"]).*?\1/gi, '')
        .replace(/javascript:/gi, '');
}
