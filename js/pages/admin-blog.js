// ============================================
// ADMIN — DevDynamics Blog
// Liste des articles, éditeur, soumission et validation (CDC 18.4 et 18.5).
// Les droits sont contrôlés par l'API ; l'interface ne montre que les actions
// permises, pour ne pas proposer un bouton qui échouerait.
// ============================================

const ARTICLE_STATES = {
  draft: ['Brouillon', 'secondary'],
  submitted: ['À valider', 'warning'],
  returned: ['Renvoyé', 'warning'],
  scheduled: ['Programmé', 'primary'],
  published: ['Publié', 'success'],
  hidden: ['Masqué', 'secondary']
};

let currentArticle = null;   // article ouvert (null : nouveau)
let articlesById = {};       // articles de la liste affichée
let articleDirty = false;
let blogProjectsLoaded = false;
let blogCategories = [];     // catégories, dans l'ordre de création
let editedCategory = null;   // catégorie en cours de renommage (null : ajout)

function isBlogAdmin() {
  const user = getStorage('user');
  return Boolean(user) && user.role === 'admin';
}

function stateBadge(article) {
  const [label, tone] = ARTICLE_STATES[article.state] || [article.state, 'secondary'];
  return `<span class="badge badge-${tone}">${label}</span>`;
}

function updateBlogBadge(count) {
  const badge = document.getElementById('blog-badge');
  if (!badge || count === null || count === undefined) return;
  badge.textContent = count;
  badge.hidden = Number(count) === 0;
}

async function refreshBlogBadge() {
  try {
    const { data } = await api.request('/blog/articles');
    updateBlogBadge(data.filter(article => article.state === 'submitted').length);
  } catch (error) {
    // Le badge n'est qu'un repère
  }
}

// ---------- Liste ----------

/** Après un envoi de newsletter : remet à jour la vue ouverte. */
function refreshArticleViews() {
  if (document.getElementById('blog-edit-view').hidden) {
    if (document.getElementById('blog-page').classList.contains('active')) loadArticles();
  } else if (currentArticle) {
    renderArticleActions(currentArticle);
  }
}

function showBlogList() {
  document.getElementById('blog-edit-view').hidden = true;
  document.getElementById('blog-list-view').hidden = false;
  currentArticle = null;
  articleDirty = false;
}

async function loadArticles() {
  showBlogList();
  const container = document.getElementById('blog-list');
  container.textContent = 'Chargement…';
  const admin = isBlogAdmin();
  document.querySelectorAll('[data-open-categories]').forEach(button => { button.hidden = !admin; });

  try {
    const { data } = await api.request('/blog/articles');
    // L'état des envois de la newsletter, pour le bouton de chaque article
    if (admin && typeof fetchNewsletterState === 'function') await fetchNewsletterState();
    articlesById = Object.fromEntries(data.map(article => [article.id, article]));
    if (admin) updateBlogBadge(data.filter(article => article.state === 'submitted').length);

    if (data.length === 0) {
      container.innerHTML = '<p style="padding:var(--spacing-md, 1rem);">Aucun article pour le moment. Commence par « Écrire un article ».</p>';
      return;
    }

    container.innerHTML = `
      <table class="table-stack">
        <thead><tr><th>Titre</th><th>Catégorie</th>${admin ? '<th>Auteur</th>' : ''}<th>État</th><th>Actions</th></tr></thead>
        <tbody>
          ${data.map(article => `
            <tr>
              <td data-label="Titre">${escapeHtml(article.title)}</td>
              <td data-label="Catégorie">${escapeHtml(article.type_label)}</td>
              ${admin ? `<td data-label="Auteur">${escapeHtml(article.author_name)}</td>` : ''}
              <td data-label="État">${stateBadge(article)}${article.publish_label && ['scheduled', 'published'].includes(article.state) ? `<br><small>${escapeHtml(article.publish_label)}</small>` : ''}</td>
              <td>
                <div class="action-buttons">
                  <button class="btn btn-primary btn-sm" onclick="openArticle(${Number(article.id)})">${article.can_edit ? 'Ouvrir' : 'Lire'}</button>
                  ${article.visible ? `<a class="btn btn-secondary btn-sm" href="..${escapeHtml(article.url)}" target="_blank" rel="noopener">Voir sur le site</a>` : ''}
                  ${admin && typeof newsletterControl === 'function' ? newsletterControl(article) : ''}
                  ${admin && ['published', 'scheduled'].includes(article.state) ? `<button class="btn btn-secondary btn-sm" onclick="setListArticleStatus(${Number(article.id)}, 'hidden')">Masquer du site</button>` : ''}
                  ${admin && article.state === 'hidden' ? `<button class="btn btn-secondary btn-sm" onclick="setListArticleStatus(${Number(article.id)}, 'published')">Réafficher</button>` : ''}
                  ${admin || article.can_edit ? `<button class="btn btn-secondary btn-sm" onclick="deleteArticle(${Number(article.id)})">Supprimer</button>` : ''}
                </div>
              </td>
            </tr>`).join('')}
        </tbody>
      </table>`;
  } catch (error) {
    container.textContent = error.message || 'Lecture impossible. Recharge la page.';
  }
}

// ---------- Catégories ----------

/** Relit les catégories et remplit la liste de l'éditeur, sans perdre le choix en cours. */
async function loadCategories() {
  blogCategories = (await api.request('/blog/categories')).data;
  const select = document.getElementById('article-type');
  const selected = select.value;
  select.innerHTML = blogCategories.map(category =>
    `<option value="${escapeHtml(category.slug)}">${escapeHtml(category.name)}</option>`).join('');
  if (blogCategories.some(category => category.slug === selected)) select.value = selected;
}

function renderCategories() {
  document.getElementById('categories-list').innerHTML = `
    <table class="table-stack">
      <thead><tr><th>Nom</th><th>Pluriel</th><th>Articles</th><th>Actions</th></tr></thead>
      <tbody>
        ${blogCategories.map(category => `
          <tr>
            <td data-label="Nom">${escapeHtml(category.name)}</td>
            <td data-label="Pluriel">${escapeHtml(category.plural)}</td>
            <td data-label="Articles">${Number(category.articles)}</td>
            <td>
              <div class="action-buttons">
                <button type="button" class="btn btn-secondary btn-sm" onclick="editCategory(${Number(category.id)})">Renommer</button>
                ${Number(category.articles) === 0 && blogCategories.length > 1 ? `<button type="button" class="btn btn-secondary btn-sm" onclick="deleteCategory(${Number(category.id)})">Supprimer</button>` : ''}
              </div>
            </td>
          </tr>`).join('')}
      </tbody>
    </table>`;
}

/** Remet le formulaire en ajout, ou le remplit pour renommer. */
function editCategory(id) {
  editedCategory = blogCategories.find(category => category.id === id) || null;
  const form = document.getElementById('category-form');
  form.reset();
  if (editedCategory) {
    form.elements.name.value = editedCategory.name;
    form.elements.plural.value = editedCategory.plural;
  }
  document.getElementById('category-form-title').textContent = editedCategory ? `Renommer « ${editedCategory.name} »` : 'Ajouter une catégorie';
  document.getElementById('category-save').textContent = editedCategory ? 'Enregistrer' : 'Ajouter';
  document.getElementById('category-cancel').hidden = !editedCategory;
  form.elements.name.focus();
}

async function openCategories() {
  try {
    await loadCategories();
  } catch (error) {
    alert(error.message || 'Les catégories ne peuvent pas être lues pour le moment.');
    return;
  }
  renderCategories();
  openModal('categories-modal');
  editCategory(null);
}

/** Après un changement : la fenêtre, la liste de l'éditeur et celle des articles suivent. */
async function refreshCategories() {
  await loadCategories();
  renderCategories();
  editCategory(null);
  if (document.getElementById('blog-edit-view').hidden) loadArticles();
}

async function saveCategory(form) {
  const renamed = editedCategory;
  const body = JSON.stringify({ name: form.elements.name.value, plural: form.elements.plural.value });
  try {
    const response = renamed
      ? await api.request(`/blog/categories/${renamed.id}`, { method: 'PUT', body })
      : await api.request('/blog/categories', { method: 'POST', body });
    showNotification(response.message, 'success');
    await refreshCategories();
    // Ajoutée depuis l'éditeur : c'est pour l'article ouvert
    const editing = !document.getElementById('blog-edit-view').hidden;
    if (!renamed && editing) {
      document.getElementById('article-type').value = response.data.slug;
      articleDirty = true;
      closeModal('categories-modal');
    }
  } catch (error) {
    alert(error.message || "L'enregistrement a échoué.");
  }
}

async function deleteCategory(id) {
  const category = blogCategories.find(item => item.id === id);
  if (!confirm(`Supprimer la catégorie « ${category.name} » ? Les abonnés de la newsletter qui l'avaient choisie ne l'auront plus dans leurs choix.`)) return;
  try {
    const response = await api.request(`/blog/categories/${id}`, { method: 'DELETE' });
    showNotification(response.message, 'success');
    await refreshCategories();
  } catch (error) {
    alert(error.message || 'La suppression a échoué.');
  }
}

// ---------- Édition ----------

async function loadBlogProjects() {
  if (blogProjectsLoaded) return;
  try {
    const { data } = await api.request('/projects');
    const select = document.getElementById('article-project');
    select.insertAdjacentHTML('beforeend', data.map(project =>
      `<option value="${Number(project.id)}">${escapeHtml(project.name)}</option>`).join(''));
    blogProjectsLoaded = true;
  } catch (error) {
    // Sans la liste, l'article se rattache simplement à aucun projet
  }
}

function setCover(path) {
  const form = document.getElementById('article-form');
  form.elements.cover_url.value = path || '';
  const preview = document.getElementById('article-cover-preview');
  preview.hidden = !path;
  if (path) preview.src = `../${path}`;
  document.getElementById('article-cover-remove').hidden = !path || form.dataset.readonly === '1';
  document.getElementById('article-cover-state').textContent = '';
}

function updateSummaryCount() {
  const summary = document.getElementById('article-summary');
  document.getElementById('article-summary-count').textContent = `(${summary.value.length} / 300)`;
}

function showWriteTab(write) {
  document.getElementById('editor-write').hidden = !write;
  document.getElementById('editor-preview').hidden = write;
  document.getElementById('editor-tab-write').classList.toggle('is-active', write);
  document.getElementById('editor-tab-preview').classList.toggle('is-active', !write);
  document.getElementById('editor-tab-write').setAttribute('aria-selected', String(write));
  document.getElementById('editor-tab-preview').setAttribute('aria-selected', String(!write));
  if (!write) renderPreview();
}

async function renderPreview() {
  const preview = document.getElementById('editor-preview');
  const content = document.getElementById('article-content').value;
  if (!content.trim()) {
    preview.innerHTML = '<p>Rien à afficher pour le moment.</p>';
    return;
  }
  preview.textContent = 'Préparation de l\'aperçu…';
  try {
    const { data } = await api.request('/blog/preview', { method: 'POST', body: JSON.stringify({ content }) });
    // Le HTML vient du serveur, converti en mode sûr comme sur le site
    preview.innerHTML = data.html;
    document.getElementById('editor-reading').textContent = `${data.reading_minutes} min de lecture`;
  } catch (error) {
    preview.textContent = error.message || 'Aperçu impossible pour le moment.';
  }
}

async function openArticle(id) {
  if (articleDirty && !confirm('Des modifications ne sont pas enregistrées. Les abandonner ?')) return;

  let article = null;
  if (id) {
    try {
      article = (await api.request(`/blog/articles/${id}`)).data;
    } catch (error) {
      alert(error.message || "L'article ne peut pas être ouvert.");
      return;
    }
  }
  try {
    await loadCategories();
  } catch (error) {
    alert(error.message || 'Les catégories ne peuvent pas être lues pour le moment.');
    return;
  }
  await loadBlogProjects();

  currentArticle = article;
  const form = document.getElementById('article-form');
  form.reset();
  const editable = !article || article.can_edit;
  form.dataset.readonly = editable ? '0' : '1';

  form.elements.title.value = article ? article.title : '';
  if (article) form.elements.type.value = article.type;
  form.elements.project_id.value = article && article.project_id ? String(article.project_id) : '';
  form.elements.summary.value = article ? article.summary : '';
  form.elements.content.value = article ? article.content : '';
  setCover(article ? article.cover_url : null);
  updateSummaryCount();
  document.getElementById('editor-reading').textContent = article ? `${article.reading_minutes} min de lecture` : '';

  for (const element of form.elements) {
    if (element.type !== 'hidden') element.disabled = !editable;
  }
  document.querySelector('#blog-edit-view .editor').toggleAttribute('data-readonly', !editable);

  document.getElementById('blog-edit-state').innerHTML = article
    ? `${stateBadge(article)} <span>${escapeHtml(article.author_name)}</span>${article.publish_label && ['scheduled', 'published', 'hidden'].includes(article.state) ? ` <span>${article.state === 'scheduled' ? 'paraîtra le' : 'publié le'} ${escapeHtml(article.publish_label)}</span>` : ''}`
    : stateBadge({ state: 'draft' });

  renderArticleNote(article);
  renderArticleActions(article);
  showWriteTab(editable);
  articleDirty = false;

  document.getElementById('blog-list-view').hidden = true;
  document.getElementById('blog-edit-view').hidden = false;
  window.scrollTo(0, 0);
  if (editable) form.elements.title.focus();
}

function renderArticleNote(article) {
  const note = document.getElementById('blog-edit-note');
  const admin = isBlogAdmin();
  let html = '';

  if (article && article.state === 'returned' && article.review_note) {
    html = `<strong>Remarque de l'admin</strong>${escapeHtml(article.review_note)}`;
  } else if (article && !admin && article.state === 'submitted') {
    html = "<strong>En attente de validation</strong>L'admin va relire l'article. Tu recevras un e-mail quand il sera publié ou renvoyé.";
  } else if (article && !admin && ['published', 'scheduled', 'hidden'].includes(article.state)) {
    html = "<strong>Article validé</strong>Il ne se modifie plus ici : pour une correction, écris à l'admin.";
  } else if (article && admin && article.state === 'submitted') {
    html = `<strong>Soumis par ${escapeHtml(article.author_name)}</strong>Relis-le, puis publie-le, programme-le ou renvoie-le avec une remarque.`;
  }
  note.innerHTML = html;
  note.hidden = !html;
}

function renderArticleActions(article) {
  const admin = isBlogAdmin();
  const actions = [];
  const editable = !article || article.can_edit;
  const state = article ? article.state : 'draft';
  const button = (label, handler, primary = false) =>
    `<button type="button" class="btn ${primary ? 'btn-primary' : 'btn-secondary'}" onclick="${handler}">${label}</button>`;

  if (editable) {
    actions.push(button(['draft', 'returned'].includes(state) ? 'Enregistrer le brouillon' : 'Enregistrer les modifications', 'saveArticle()', !admin && !['draft', 'returned'].includes(state)));
  }
  if (!admin && editable && ['draft', 'returned'].includes(state)) {
    actions.push(button("Soumettre à l'admin", 'submitArticle()', true));
  }
  if (admin) {
    if (['draft', 'submitted', 'returned'].includes(state)) actions.push(button('Publier ou programmer', 'openPublish(false)', true));
    if (state === 'submitted') actions.push(button('Renvoyer avec une remarque', 'openReturn()'));
    if (state === 'scheduled') {
      actions.push(button('Changer la date', 'openPublish(true)', true));
      actions.push(button('Annuler la programmation', "setArticleStatus('draft')"));
      actions.push(button('Masquer du site', "setArticleStatus('hidden')"));
    }
    if (state === 'published') {
      actions.push(button('Masquer du site', "setArticleStatus('hidden')"));
      actions.push(button('Dépublier', "setArticleStatus('draft')"));
    }
    if (state === 'hidden') actions.push(button('Réafficher', "setArticleStatus('published')", true));
  }
  // L'admin supprime dans tous les états ; un rédacteur, ses brouillons seulement
  if (article && (admin || editable)) {
    actions.push(button('Supprimer', `deleteArticle(${Number(article.id)})`));
  }
  if (admin && article && typeof newsletterControl === 'function') {
    const control = newsletterControl(article, false);
    if (control) actions.push(control);
  }
  if (article && article.visible) {
    actions.push(`<a class="btn btn-secondary" href="..${escapeHtml(article.url)}" target="_blank" rel="noopener">Voir sur le site</a>`);
  }
  document.getElementById('article-actions').innerHTML = actions.join('');
}

/** Enregistre le formulaire. Rend l'identifiant de l'article, ou null. */
async function saveArticle(quiet = false) {
  const form = document.getElementById('article-form');
  if (form.dataset.readonly === '1') return currentArticle ? currentArticle.id : null;
  if (!form.reportValidity()) return null;

  const data = Object.fromEntries(new FormData(form).entries());
  try {
    if (currentArticle) {
      await api.request(`/blog/articles/${currentArticle.id}`, { method: 'PUT', body: JSON.stringify(data) });
    } else {
      const { data: created } = await api.request('/blog/articles', { method: 'POST', body: JSON.stringify(data) });
      currentArticle = { id: created.id };
    }
    articleDirty = false;
    if (!quiet) {
      showNotification('Article enregistré.', 'success');
      await openArticle(currentArticle.id);
    }
    return currentArticle.id;
  } catch (error) {
    alert(error.message || "L'enregistrement a échoué.");
    return null;
  }
}

async function submitArticle() {
  const id = await saveArticle(true);
  if (!id) return;
  if (!confirm("Soumettre l'article à l'admin ? Tu ne pourras plus le modifier, sauf s'il t'est renvoyé.")) {
    openArticle(id);
    return;
  }
  try {
    await api.request(`/blog/articles/${id}/submit`, { method: 'POST' });
    showNotification("Article soumis. L'admin est prévenu.", 'success');
    loadArticles();
  } catch (error) {
    alert(error.message || 'La soumission a échoué.');
    openArticle(id);
  }
}

function openPublish(later) {
  const form = document.getElementById('publish-form');
  form.reset();
  form.elements.when.value = later ? 'later' : 'now';
  document.getElementById('publish-at-group').hidden = !later;
  form.elements.publish_at.value = currentArticle && currentArticle.publish_at_local && currentArticle.state === 'scheduled'
    ? currentArticle.publish_at_local : '';
  document.getElementById('publish-submit').textContent = later ? 'Programmer' : 'Publier';
  openModal('publish-modal');
}

function openReturn() {
  document.getElementById('return-form').reset();
  openModal('return-modal');
}

async function setArticleStatus(status, extra = {}) {
  const questions = {
    hidden: "Masquer l'article ? Il disparaît du site mais reste ici ; son adresse est gardée.",
    draft: "Retirer l'article du site et le remettre en brouillon ?"
  };
  if (questions[status] && !confirm(questions[status])) return;

  // Les modifications en cours partent avec la décision, et un nouvel
  // article est d'abord enregistré
  if ((articleDirty || !currentArticle) && !(await saveArticle(true))) return;
  try {
    const response = await api.request(`/blog/articles/${currentArticle.id}/status`, {
      method: 'PUT',
      body: JSON.stringify({ status, ...extra })
    });
    showNotification(response.message, 'success');
    closeModal('publish-modal');
    closeModal('return-modal');
    await openArticle(currentArticle.id);
  } catch (error) {
    alert(error.message || 'Le changement a échoué.');
  }
}

/** Masquer ou réafficher depuis la liste, sans ouvrir l'article. */
async function setListArticleStatus(id, status) {
  const article = articlesById[id];
  if (status === 'hidden' && !confirm(`Masquer « ${article.title} » ? Il disparaît du site mais reste ici, et son adresse est gardée pour le réafficher.`)) return;
  try {
    const response = await api.request(`/blog/articles/${id}/status`, { method: 'PUT', body: JSON.stringify({ status }) });
    showNotification(response.message, 'success');
    loadArticles();
  } catch (error) {
    alert(error.message || 'Le changement a échoué.');
  }
}

async function deleteArticle(id) {
  const article = articlesById[id] || currentArticle;
  // Un article en ligne mérite un avertissement : son lien, peut-être déjà
  // partagé, mènera ensuite à « article introuvable ».
  const online = ['published', 'scheduled'].includes(article.state);
  const question = online
    ? `Supprimer définitivement « ${article.title} » ? Il disparaît du site, et les liens déjà partagés mèneront à « article introuvable ». Pour le retirer sans le perdre, utilise plutôt « Masquer du site ».`
    : `Supprimer définitivement « ${article.title} » ?`;
  if (!confirm(question)) return;
  try {
    await api.request(`/blog/articles/${id}`, { method: 'DELETE' });
    articleDirty = false;
    showNotification('Article supprimé.', 'success');
    loadArticles();
  } catch (error) {
    alert(error.message || 'La suppression a échoué.');
  }
}

// ---------- Barre de mise en forme ----------

function insertMarkdown(before, after = '', placeholder = '') {
  const area = document.getElementById('article-content');
  const start = area.selectionStart;
  const end = area.selectionEnd;
  const selected = area.value.slice(start, end) || placeholder;
  area.setRangeText(before + selected + after, start, end, 'end');
  // La sélection retombe sur le texte à remplacer
  area.setSelectionRange(start + before.length, start + before.length + selected.length);
  area.focus();
  articleDirty = true;
}

/** Préfixe chaque ligne sélectionnée (titres, listes, citations). */
function prefixLines(prefix, numbered = false) {
  const area = document.getElementById('article-content');
  const lineStart = area.value.lastIndexOf('\n', area.selectionStart - 1) + 1;
  const end = area.selectionEnd;
  const lines = area.value.slice(lineStart, end).split('\n');
  const text = lines.map((line, index) => (numbered ? `${index + 1}. ` : prefix) + line.replace(/^(#{1,6} |> |- |\d+\. )/, '')).join('\n');
  area.setRangeText(text, lineStart, end, 'end');
  area.focus();
  articleDirty = true;
}

/** Un bloc a besoin d'une ligne vide avant lui pour être reconnu. */
function blockGap() {
  const area = document.getElementById('article-content');
  const before = area.value.slice(0, area.selectionStart);
  if (before === '' || before.endsWith('\n\n')) return '';
  return before.endsWith('\n') ? '\n' : '\n\n';
}

const MARKDOWN_ACTIONS = {
  h2: () => prefixLines('## '),
  h3: () => prefixLines('### '),
  bold: () => insertMarkdown('**', '**', 'texte en gras'),
  italic: () => insertMarkdown('*', '*', 'texte en italique'),
  ul: () => prefixLines('- '),
  ol: () => prefixLines('', true),
  quote: () => prefixLines('> '),
  code: () => insertMarkdown('`', '`', 'code'),
  link: () => {
    const url = prompt('Adresse du lien (https://…, ou mailto: pour un e-mail) :', 'https://');
    if (!url || url === 'https://') return;
    if (!/^(https?:\/\/|mailto:|\/)/i.test(url.trim())) {
      alert('Le lien doit commencer par https://, http:// ou mailto:');
      return;
    }
    insertMarkdown('[', `](${url.trim()})`, 'texte du lien');
  },
  image: () => document.getElementById('article-image-file').click(),
  table: () => insertMarkdown(`${blockGap()}| Colonne 1 | Colonne 2 |\n| --- | --- |\n| `, ' | valeur |\n', 'valeur'),
  codeblock: () => {
    const language = prompt('Langage du code, pour les couleurs (html, css, javascript, php, python, bash…). Laisse vide si aucun :', '');
    if (language === null) return;
    const clean = language.trim().toLowerCase().replace(/[^a-z0-9+#-]/g, '');
    insertMarkdown(`${blockGap()}\`\`\`${clean}\n`, '\n```\n', 'ton code ici');
  }
};

document.querySelector('.editor-toolbar').addEventListener('click', (event) => {
  const button = event.target.closest('[data-md]');
  if (button && MARKDOWN_ACTIONS[button.dataset.md]) MARKDOWN_ACTIONS[button.dataset.md]();
});

// Tabulation dans un bloc de code plutôt que changement de champ
document.getElementById('article-content').addEventListener('keydown', (event) => {
  if (event.key === 'Tab' && !event.shiftKey && !event.ctrlKey && !event.altKey) {
    event.preventDefault();
    insertMarkdown('    ');
  }
});

document.getElementById('article-image-file').addEventListener('change', async (event) => {
  const file = event.target.files[0];
  event.target.value = '';
  if (!file) return;
  const description = prompt("Décris l'image en quelques mots (pour les personnes qui ne la voient pas) :", '') || '';
  try {
    showNotification("Envoi de l'image…", 'info');
    const path = await uploadAdminImage(file);
    insertMarkdown(`${blockGap()}![${description.replace(/[\[\]]/g, '')}](${path})\n`);
  } catch (error) {
    alert(error.message);
  }
});

document.getElementById('article-cover-file').addEventListener('change', async (event) => {
  const file = event.target.files[0];
  if (!file) return;
  const state = document.getElementById('article-cover-state');
  state.textContent = "Envoi de l'image…";
  try {
    setCover(await uploadAdminImage(file));
    articleDirty = true;
  } catch (error) {
    state.textContent = error.message;
  } finally {
    event.target.value = '';
  }
});

document.getElementById('article-cover-remove').addEventListener('click', () => {
  setCover(null);
  articleDirty = true;
});

// ---------- Démarrage ----------

document.querySelectorAll('[data-open-categories]').forEach(button => button.addEventListener('click', openCategories));
document.getElementById('category-cancel').addEventListener('click', () => editCategory(null));
document.getElementById('category-form').addEventListener('submit', (event) => {
  event.preventDefault();
  saveCategory(event.target);
});
document.getElementById('add-article-btn').addEventListener('click', () => openArticle(null));
document.getElementById('blog-back').addEventListener('click', () => {
  if (articleDirty && !confirm('Des modifications ne sont pas enregistrées. Les abandonner ?')) return;
  articleDirty = false;
  loadArticles();
});
document.getElementById('editor-tab-write').addEventListener('click', () => showWriteTab(true));
document.getElementById('editor-tab-preview').addEventListener('click', () => showWriteTab(false));
document.getElementById('article-summary').addEventListener('input', updateSummaryCount);
document.getElementById('article-form').addEventListener('input', () => { articleDirty = true; });
document.getElementById('article-form').addEventListener('submit', (event) => event.preventDefault());

document.querySelectorAll('#publish-form input[name="when"]').forEach((radio) => {
  radio.addEventListener('change', () => {
    const later = document.getElementById('publish-form').elements.when.value === 'later';
    document.getElementById('publish-at-group').hidden = !later;
    document.getElementById('publish-at').required = later;
    document.getElementById('publish-submit').textContent = later ? 'Programmer' : 'Publier';
  });
});

document.getElementById('publish-form').addEventListener('submit', (event) => {
  event.preventDefault();
  const form = event.target;
  const later = form.elements.when.value === 'later';
  if (later && !form.elements.publish_at.value) {
    alert('Choisis la date et l\'heure de publication.');
    return;
  }
  setArticleStatus('published', { publish_at: later ? form.elements.publish_at.value : '' });
});

document.getElementById('return-form').addEventListener('submit', (event) => {
  event.preventDefault();
  setArticleStatus('returned', { note: event.target.elements.note.value });
});

window.addEventListener('beforeunload', (event) => {
  if (articleDirty) event.preventDefault();
});
