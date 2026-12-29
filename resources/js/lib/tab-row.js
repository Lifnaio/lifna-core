// Fades the side of a tab row that has more to scroll to. Without it a phone gives no sign that it does.
const markRow = row => {
    const left = row.scrollLeft;
    row.toggleAttribute('data-more-before', left > 1);
    row.toggleAttribute('data-more-after', left + row.clientWidth < row.scrollWidth - 1);
};

document.querySelectorAll('[data-lifna-tabs]').forEach(row => {
    row.addEventListener('scroll', () => markRow(row), { passive: true });
    new ResizeObserver(() => markRow(row)).observe(row);
});
