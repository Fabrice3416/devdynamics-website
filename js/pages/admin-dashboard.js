// ============================================
// ADMINISTRATION — navigation, tableau de bord, utilisateurs
// ============================================

// Avant l'affichage : une session invalide ne doit rien voir de l'interface
(function() {
  if (!sessionAdminValide()) {
    renvoyerVersConnexion();
    throw new Error('Access denied - redirecting');
  }
})();

const PAGE_TITLES = {
  dashboard: 'Tableau de bord',
  blog: 'Blog',
  newsletter: 'Newsletter',
  account: 'Mon compte',
  projects: 'Projets',
  forms: 'Formulaires',
  testimonials: 'Témoignages',
  contact: 'Messages',
  partners: 'Partenaires',
  organization: 'Organisation',
  presence: 'Feuille de présence',
  users: 'Comptes'
};

// Un rédacteur n'a que le blog et son compte. L'API le refuse ailleurs de
// toute façon : ceci évite seulement de lui montrer des écrans vides.
const EDITOR_PAGES = ['blog', 'account'];

function currentRole() {
  const user = getStorage('user');
  return user ? user.role : null;
}

function pageAllowed(page) {
  return Boolean(PAGE_TITLES[page]) && (currentRole() === 'admin' || EDITOR_PAGES.includes(page));
}

const PAGE_LOADERS = {
  dashboard: () => loadDashboard(),
  blog: () => loadArticles(),
  newsletter: () => loadNewsletter(),
  account: () => loadAccount(),
  projects: () => loadProjects(),
  forms: () => loadForms(),
  testimonials: () => loadProjectTestimonials(),
  contact: () => loadContactMessages(),
  partners: () => loadPartners(),
  organization: () => loadOrganizationForm(),
  presence: () => loadPresence(),
  users: () => loadUsers()
};

function escapeHtml(s) {
  if (s === null || s === undefined) return '';
  return String(s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

function setSidebarOpen(open) {
  document.getElementById('admin-sidebar').classList.toggle('active', open);
  document.getElementById('sidebar-backdrop').hidden = !open;
  const toggle = document.querySelector('.mobile-menu-toggle');
  toggle.setAttribute('aria-expanded', String(open));
  toggle.setAttribute('aria-label', open ? 'Fermer le menu' : 'Ouvrir le menu');
}

function switchPage(page) {
  if (!pageAllowed(page)) page = currentRole() === 'admin' ? 'dashboard' : 'blog';

  document.querySelectorAll('.page-content').forEach(section => {
    section.classList.toggle('active', section.id === `${page}-page`);
  });
  document.querySelectorAll('.menu-item[data-page]').forEach((item) => {
    const active = item.dataset.page === page;
    item.classList.toggle('active', active);
    if (active) item.setAttribute('aria-current', 'page');
    else item.removeAttribute('aria-current');
  });
  document.getElementById('page-title').textContent = PAGE_TITLES[page];
  document.title = `${PAGE_TITLES[page]} | Administration DevDynamics`;
  setSidebarOpen(false);
  PAGE_LOADERS[page]();
}

// ---------- Tableau de bord ----------

async function loadDashboard() {
  loadAudience();
  const container = document.getElementById('dashboard-stats');
  const tiles = [
    ['messages_new', 'Messages non lus', 'contact'],
    ['testimonials_pending', 'Témoignages en attente', 'testimonials'],
    ['forms_open', 'Formulaires ouverts', 'forms'],
    ['responses_week', 'Réponses sur 7 jours', 'forms'],
    ['articles_submitted', 'Articles à valider', 'blog'],
    ['projects_published', 'Projets publiés', 'projects']
  ];

  try {
    const { data } = await api.request('/admin/dashboard/stats');
    updateBlogBadge(data.articles_submitted);
    container.innerHTML = tiles.map(([key, label, page]) => `
      <button type="button" class="stat-card" onclick="switchPage('${page}')">
        <span class="stat-value">${data[key] === null ? '-' : Number(data[key])}</span>
        <span class="stat-label">${label}</span>
      </button>`).join('');
  } catch (error) {
    container.textContent = error.message || 'Lecture impossible. Recharge la page.';
  }
}

async function loadAudience() {
  const container = document.getElementById('dashboard-audience');
  try {
    const { data } = await api.request('/admin/audience');
    container.innerHTML = `
      <table>
        <caption class="audience-caption">${Number(data.week)} page(s) vue(s) sur 7 jours, ${Number(data.month)} sur 30 jours</caption>
        <thead><tr><th>Pages les plus vues sur 30 jours</th><th>Vues</th></tr></thead>
        <tbody>${data.pages.map(page => `
          <tr><td><a href="..${escapeHtml(page.path)}" target="_blank" rel="noopener">${escapeHtml(page.path)}</a></td><td>${Number(page.views)}</td></tr>`).join('')
          || '<tr><td colspan="2">Aucune visite comptée pour le moment.</td></tr>'}
        </tbody>
      </table>`;
  } catch (error) {
    container.textContent = error.message || 'Lecture impossible. Recharge la page.';
  }
}

// ---------- Comptes ----------

const ROLE_LABELS = { admin: 'Admin', editor: 'Rédacteur' };
let usersById = {};

async function loadUsers() {
  const container = document.getElementById('users-list');
  container.textContent = 'Chargement…';

  try {
    const { data } = await api.request('/admin/users');
    const current = getStorage('user');
    usersById = Object.fromEntries(data.map(user => [user.id, user]));

    container.innerHTML = `
      <table class="table-stack">
        <thead><tr><th>Nom</th><th>E-mail</th><th>Rôle</th><th>État</th><th>Actions</th></tr></thead>
        <tbody>
          ${data.map(user => {
            const id = Number(user.id);
            const active = Number(user.is_active) === 1;
            const self = current && Number(current.id) === id;
            return `
            <tr>
              <td data-label="Nom">${escapeHtml(user.full_name)}</td>
              <td data-label="E-mail">${escapeHtml(user.email)}</td>
              <td data-label="Rôle"><span class="badge badge-primary">${ROLE_LABELS[user.role] || escapeHtml(user.role)}</span></td>
              <td data-label="État"><span class="badge badge-${active ? 'success' : 'secondary'}">${active ? 'Actif' : 'Désactivé'}</span></td>
              <td>${self ? 'Ton compte' : `
                <div class="action-buttons">
                  <button class="btn btn-secondary btn-sm" onclick="setUserActive(${id}, ${!active})">${active ? 'Désactiver' : 'Réactiver'}</button>
                  <button class="btn btn-secondary btn-sm" onclick="setUserRole(${id})">${user.role === 'admin' ? 'Passer rédacteur' : 'Passer admin'}</button>
                  <button class="btn btn-secondary btn-sm" onclick="deleteUser(${id})">Supprimer</button>
                </div>`}</td>
            </tr>`;
          }).join('')}
        </tbody>
      </table>`;
  } catch (error) {
    container.textContent = error.message || 'Lecture impossible. Recharge la page.';
  }
}

async function setUserActive(id, active) {
  const user = usersById[id];
  if (!active && !confirm(`Désactiver le compte de ${user.full_name} ? Il ne pourra plus se connecter ; ses articles publiés restent en ligne.`)) return;
  try {
    await api.request(`/admin/users/${id}/active`, { method: 'PUT', body: JSON.stringify({ active }) });
    loadUsers();
  } catch (error) {
    alert(error.message || 'Le changement a échoué.');
  }
}

async function setUserRole(id) {
  const user = usersById[id];
  const role = user.role === 'admin' ? 'editor' : 'admin';
  const question = role === 'admin'
    ? `Donner à ${user.full_name} l'accès à toute l'administration ?`
    : `Limiter ${user.full_name} au blog ? Ses articles passeront par la validation d'un admin.`;
  if (!confirm(question)) return;
  try {
    await api.request(`/admin/users/${id}/role`, { method: 'PUT', body: JSON.stringify({ role }) });
    loadUsers();
  } catch (error) {
    alert(error.message || 'Le changement a échoué.');
  }
}

async function deleteUser(id) {
  if (!confirm(`Supprimer définitivement le compte de ${usersById[id].full_name} ? Ses articles restent, sous son nom.`)) return;
  try {
    await api.request(`/admin/users/${id}`, { method: 'DELETE' });
    loadUsers();
  } catch (error) {
    alert(error.message || 'La suppression a échoué.');
  }
}

document.getElementById('add-user-btn').addEventListener('click', () => {
  document.getElementById('user-form').reset();
  openModal('user-modal');
});

document.getElementById('user-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const data = Object.fromEntries(new FormData(event.target).entries());
  try {
    await api.request('/auth/register', { method: 'POST', body: JSON.stringify(data) });
    closeModal('user-modal');
    loadUsers();
  } catch (error) {
    alert(error.message || 'La création a échoué.');
  }
});

// ---------- Mon compte ----------

function loadAccount() {
  const user = getStorage('user');
  document.getElementById('account-summary').textContent = user
    ? `${user.full_name}, ${user.email}, ${ROLE_LABELS[user.role] || user.role}.`
    : '';
}

document.getElementById('password-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.target;
  const status = document.getElementById('password-status');
  const show = (message, type) => {
    status.textContent = message;
    status.className = `form-status is-${type}`;
    status.hidden = false;
  };

  if (form.elements.new_password.value !== form.elements.confirm.value) {
    show('Les deux nouveaux mots de passe ne sont pas identiques.', 'error');
    return;
  }
  try {
    const response = await api.request('/auth/password', {
      method: 'PUT',
      body: JSON.stringify({
        current_password: form.elements.current_password.value,
        new_password: form.elements.new_password.value
      })
    });
    form.reset();
    show(response.message, 'success');
  } catch (error) {
    show(error.message || 'Le changement a échoué.', 'error');
  }
});

// ---------- Démarrage ----------

document.addEventListener('DOMContentLoaded', () => {
  const user = getStorage('user');
  if (user) document.getElementById('user-name').textContent = user.full_name;

  // Menu réduit pour un rédacteur
  document.querySelectorAll('.menu-item[data-page]').forEach((item) => {
    item.hidden = !pageAllowed(item.dataset.page);
  });
  if (currentRole() === 'admin') refreshBlogBadge();

  document.querySelectorAll('.menu-item[data-page]').forEach((item) => {
    item.addEventListener('click', (event) => {
      event.preventDefault();
      history.replaceState(null, '', `#${item.dataset.page}`);
      switchPage(item.dataset.page);
    });
  });

  document.querySelector('.mobile-menu-toggle').addEventListener('click', () => {
    setSidebarOpen(!document.getElementById('admin-sidebar').classList.contains('active'));
  });
  document.getElementById('sidebar-backdrop').addEventListener('click', () => setSidebarOpen(false));
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') setSidebarOpen(false);
  });

  document.getElementById('logout-btn').addEventListener('click', () => {
    api.logout();
    removeStorage('user');
    window.location.href = 'admin-login.html';
  });

  switchPage(window.location.hash.slice(1) || (currentRole() === 'admin' ? 'dashboard' : 'blog'));
});
