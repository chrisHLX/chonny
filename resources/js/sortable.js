// x-sortable                 -> drag handle defaults to `.ordering-item` (quiz ordering questions)
// x-sortable=".guide-step"   -> any other handle selector, passed through verbatim
//
// The expression is used as a raw CSS selector and is deliberately NOT evaluated as an Alpine
// expression — every call site is a literal class selector, and evaluating it would mean a
// handle could depend on component state that changes after Sortable is already bound.
//
// SortableJS is loaded only when a page has an x-sortable list (2026-12-24): the quiz's ordering
// questions and the guide builder. Every other page skipped its ~15 KB. Vite splits the dynamic
// import into its own file, fetched once and then cached.
let sortableModule;
const loadSortable = () => (sortableModule ??= import('sortablejs').then(m => m.default));

export default function (Alpine) {
    Alpine.directive('sortable', (el, { expression }, { cleanup }) => {
        let gone = false;
        cleanup(() => { gone = true; el.sortable?.destroy(); });
        loadSortable().then(Sortable => {
            if (gone) return;
            el.sortable = Sortable.create(el, {
                animation: 150,
                handle: expression || '.ordering-item',
                dataIdAttr: 'data-value',
                onEnd() {
                    el.dispatchEvent(
                        new CustomEvent('sorted', {
                            detail: el.sortable.toArray()
                        })
                    );
                }
            });
        });
    });
}
