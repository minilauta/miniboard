/**
 * Highlights the search terms in the text of the search results.
 *
 * NOTE: done on the text nodes in the browser instead of the rendered HTML on the server, replacing inside the HTML
 * of a post could break its tags and entities.
 */
(function() {
    const results = document.getElementById('search-results');
    if (results == null) {
        return;
    }

    let terms = [];
    try {
        terms = JSON.parse(results.dataset.terms || '[]');
    } catch (error) {
        return;
    }
    if (!Array.isArray(terms) || terms.length === 0) {
        return;
    }

    // longer terms first, so a term that contains another term is highlighted as a whole
    const escaped = terms
        .slice()
        .sort((a, b) => b.length - a.length)
        .map((term) => term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    let regex = null;
    try {
        regex = new RegExp(escaped.join('|'), 'giu');
    } catch (error) {
        // NOTE: the unicode flag is not supported (IE, FF < 46)
        regex = new RegExp(escaped.join('|'), 'gi');
    }

    // NOTE: IE 8 has no TreeWalker
    function get_text_nodes(node) {
        if (node.nodeType === 3) {
            return [node];
        }
        return Array.from(node.childNodes).reduce((nodes, child) => nodes.concat(get_text_nodes(child)), []);
    }

    results.querySelectorAll('.post-subject, .post-message').forEach((root) => {
        get_text_nodes(root).forEach((node) => {
            const text = node.nodeValue;
            const fragment = document.createDocumentFragment();
            let last = 0;

            for (const match of text.matchAll(regex)) {
                if (match[0].length === 0) {
                    continue;
                }
                fragment.appendChild(document.createTextNode(text.slice(last, match.index)));
                const mark = document.createElement('mark');
                mark.textContent = match[0];
                fragment.appendChild(mark);
                last = match.index + match[0].length;
            }

            if (last > 0) {
                fragment.appendChild(document.createTextNode(text.slice(last)));
                node.parentNode.replaceChild(fragment, node);
            }
        });
    });
})();
