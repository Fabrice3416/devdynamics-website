// ============================================
// ADMIN — Newsletter du blog (CDC v1.5, point 19). Admin seulement.
// L'envoi avance par lots : la page rappelle l'API tant qu'il reste des
// abonnés, et s'arrête si on la ferme ou au plafond du jour.
// ============================================

let newsletterState = null;   // dernière lecture de /newsletter
let sendRunning = false;

const SUBSCRIBER_STATUS = {
  active: ['Abonné', 'success'],
  pending: ['À confirmer', 'secondary'],
  unsubscribed: ['Désabonné', 'secondary']
};

/** Relit les chiffres et l'état des envois. Rend null si la newsletter n'est pas prête. */
async function fetchNewsletterState() {
  try {
    newsletterState = (await api.request('/newsletter')).data;
  } catch (error) {
    newsletterState = null;
  }
  return newsletterState;
}

function newsletterSendOf(articleId) {
  if (!newsletterState) return null;
  return newsletterState.sends.find(send => send.article_id === Number(articleId)) || null;
}

/** Le bouton ou l'état d'envoi d'un article visible, pour la liste et l'éditeur. */
function newsletterControl(article, small = true) {
  if (!newsletterState || !article.visible) return '';
  const size = small ? ' btn-sm' : '';
  const send = newsletterSendOf(article.id);
  if (send && send.status === 'done') {
    return `<span class="newsletter-sent">Envoyé${send.finished_label ? ` le ${escapeHtml(send.finished_label)}` : ''} : ${Number(send.sent)} e-mail(s)${send.failed ? `, ${Number(send.failed)} échec(s)` : ''}</span>`;
  }
  const label = send ? "Reprendre l'envoi" : 'Envoyer aux abonnés';
  return `<button class="btn btn-secondary${size}" onclick="startNewsletterSend(${Number(article.id)})">${label}</button>`;
}

// ---------- Section Newsletter ----------

async function loadNewsletter() {
  const stats = document.getElementById('newsletter-stats');
  const list = document.getElementById('newsletter-list');
  list.textContent = 'Chargement…';

  try {
    newsletterState = (await api.request('/newsletter')).data;
  } catch (error) {
    stats.innerHTML = '';
    list.textContent = error.message || 'Lecture impossible. Recharge la page.';
    return;
  }

  const { counts, categories, subscribers } = newsletterState;
  stats.innerHTML = [
    [counts.active, 'Abonnés actifs'],
    ...categories.map(category => [category.subscribers, `Reçoivent : ${category.plural}`]),
    [counts.pending, 'En attente de confirmation'],
    [`${newsletterState.remaining_today} / ${newsletterState.daily_limit}`, 'Envois encore possibles sur 24 h']
  ].map(([value, label]) => `
    <div class="stat-card"><span class="stat-value">${escapeHtml(value)}</span><span class="stat-label">${escapeHtml(label)}</span></div>`).join('');

  if (subscribers.length === 0) {
    list.innerHTML = '<p style="padding:1rem;">Aucun abonné pour le moment. Le formulaire est sur la page du blog et au bas de chaque article.</p>';
    return;
  }
  list.innerHTML = `
    <table class="table-stack">
      <thead><tr><th>E-mail</th><th>Reçoit</th><th>État</th><th>Depuis</th><th>Actions</th></tr></thead>
      <tbody>
        ${subscribers.map(subscriber => {
          const [label, tone] = SUBSCRIBER_STATUS[subscriber.status] || [subscriber.status, 'secondary'];
          return `
          <tr>
            <td data-label="E-mail">${escapeHtml(subscriber.email)}</td>
            <td data-label="Reçoit">${escapeHtml(subscriber.categories.join(', ')) || 'Rien'}</td>
            <td data-label="État"><span class="badge badge-${tone}">${label}</span></td>
            <td data-label="Depuis">${escapeHtml(subscriber.since_label)}</td>
            <td><button class="btn btn-secondary btn-sm" onclick="removeSubscriber(${Number(subscriber.id)})">Retirer</button></td>
          </tr>`;
        }).join('')}
      </tbody>
    </table>`;
}

async function removeSubscriber(id) {
  const subscriber = newsletterState.subscribers.find(item => item.id === id);
  if (!confirm(`Retirer définitivement ${subscriber.email} de la liste ? Ses données sont effacées. Pour simplement arrêter les envois, la personne peut se désabonner elle-même.`)) return;
  try {
    await api.request(`/newsletter/subscribers/${id}`, { method: 'DELETE' });
    loadNewsletter();
  } catch (error) {
    alert(error.message || 'Le retrait a échoué.');
  }
}

// ---------- Envoi d'un article ----------

function showSendProgress(data, message) {
  const progress = document.getElementById('send-progress');
  progress.max = Math.max(1, data.total);
  progress.value = data.sent + data.failed;
  document.getElementById('send-status').textContent =
    `${data.sent} envoyé(s)${data.failed ? `, ${data.failed} échec(s)` : ''} sur ${data.total}. ${message || ''}`;
}

async function startNewsletterSend(articleId) {
  if (sendRunning) return;
  await fetchNewsletterState();
  const article = (typeof articlesById !== 'undefined' && articlesById[articleId]) || currentArticle;
  if (!newsletterState || !article) {
    alert('La newsletter ne peut pas être lue pour le moment.');
    return;
  }
  const category = newsletterState.categories.find(item => item.slug === article.type);
  const audience = category ? category.subscribers : 0;
  const categoryName = category ? category.plural : article.type;
  const resuming = Boolean(newsletterSendOf(articleId));
  if (!resuming && audience === 0) {
    alert(`Aucun abonné ne reçoit encore la catégorie « ${categoryName} ».`);
    return;
  }
  if (!resuming && !confirm(`Envoyer « ${article.title} » aux ${audience} abonné(s) de la catégorie « ${categoryName} » ? Un article ne part qu'une fois.`)) return;

  document.getElementById('send-title').textContent = `« ${article.title} »`;
  document.getElementById('send-status').textContent = 'Envoi en cours…';
  document.getElementById('send-progress').value = 0;
  document.getElementById('send-stop').textContent = 'Mettre en pause';
  openModal('send-modal');

  sendRunning = true;
  let last = null;
  try {
    while (sendRunning) {
      const response = await api.request(`/newsletter/articles/${articleId}/send`, { method: 'POST' });
      last = response.data;
      showSendProgress(last, last.status === 'done' ? 'Envoi terminé.' : '');
      if (last.status === 'done') break;
      if (last.limit_reached) {
        showSendProgress(last, `Plafond du jour atteint (${last.daily_limit} envois sur 24 h). Reprends l'envoi demain.`);
        break;
      }
    }
    if (!sendRunning && last && last.status !== 'done') {
      showSendProgress(last, "En pause. « Reprendre l'envoi » le terminera sans doublon.");
    }
  } catch (error) {
    document.getElementById('send-status').textContent = `${error.message || "L'envoi a échoué."} Rien n'est perdu : tu pourras reprendre l'envoi.`;
  } finally {
    sendRunning = false;
    document.getElementById('send-stop').textContent = 'Fermer';
    await fetchNewsletterState();
    if (typeof refreshArticleViews === 'function') refreshArticleViews();
  }
}

document.getElementById('send-stop').addEventListener('click', () => {
  if (sendRunning) {
    sendRunning = false;
    document.getElementById('send-stop').textContent = 'Fermer';
    return;
  }
  closeModal('send-modal');
});
document.getElementById('send-close').addEventListener('click', () => {
  sendRunning = false;
  closeModal('send-modal');
});

window.addEventListener('beforeunload', (event) => {
  if (sendRunning) event.preventDefault();
});
