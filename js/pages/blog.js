// ============================================
// BLOG — page d'un article : coloration du code, boutons Copier
// Sans JavaScript, l'article reste entièrement lisible et le code s'affiche
// en police à chasse fixe, sans couleurs.
// ============================================

(function () {
  async function copy(text, label) {
    const original = label.textContent;
    try {
      await navigator.clipboard.writeText(text);
      label.textContent = 'Copié';
    } catch (error) {
      label.textContent = 'Copie impossible';
    }
    setTimeout(() => { label.textContent = original; }, 2000);
  }

  document.querySelectorAll('.prose pre > code').forEach((code) => {
    const pre = code.parentElement;
    const language = (code.className.match(/language-([\w+#-]+)/) || [])[1];

    // Seuls les blocs dont la langue est indiquée et connue sont colorés :
    // une langue devinée se trompe souvent sur des extraits courts.
    if (window.hljs && language && window.hljs.getLanguage(language)) {
      window.hljs.highlightElement(code);
    }

    const block = document.createElement('div');
    block.className = 'code-block';
    pre.replaceWith(block);
    block.appendChild(pre);

    if (!navigator.clipboard) return;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'copy-code';
    button.innerHTML = '<i class="ti ti-copy" aria-hidden="true"></i> <span>Copier</span>';
    button.setAttribute('aria-label', 'Copier le code');
    // Le texte d'origine, pas celui de l'affichage coloré
    button.addEventListener('click', () => copy(code.textContent, button.querySelector('span')));
    block.appendChild(button);
  });

  document.querySelectorAll('[data-copy-link]').forEach((button) => {
    if (!navigator.clipboard) return;
    button.hidden = false;
    button.addEventListener('click', () => copy(button.dataset.copyLink, button.querySelector('span')));
  });
})();
