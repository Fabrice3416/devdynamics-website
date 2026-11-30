// ============================================
// MOT DE PASSE OUBLIÉ — demande du lien, puis choix du nouveau mot de passe
// ============================================

(function () {
  const token = new URLSearchParams(window.location.search).get('t');
  const status = document.getElementById('reset-status');
  const forgotForm = document.getElementById('forgot-form');
  const resetForm = document.getElementById('reset-form');

  function showStatus(message, type) {
    status.textContent = message;
    status.className = `form-status is-${type}`;
    status.hidden = false;
  }

  async function send(form, endpoint, body) {
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    status.hidden = true;
    try {
      const response = await api.request(endpoint, { method: 'POST', body: JSON.stringify(body) });
      return response.message;
    } catch (error) {
      showStatus(error.message || 'La demande a échoué. Réessaie dans un instant.', 'error');
      return null;
    } finally {
      button.disabled = false;
    }
  }

  if (token) {
    document.getElementById('reset-title').textContent = 'Nouveau mot de passe';
    resetForm.hidden = false;
    resetForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      const password = resetForm.elements.password.value;
      if (password !== resetForm.elements.confirm.value) {
        showStatus('Les deux mots de passe ne sont pas identiques.', 'error');
        return;
      }
      const message = await send(resetForm, '/auth/reset', { token, password });
      if (message) {
        resetForm.hidden = true;
        // Le lien ne sert qu'une fois : on le retire de l'adresse
        history.replaceState(null, '', window.location.pathname);
        showStatus(message, 'success');
      }
    });
  } else {
    forgotForm.hidden = false;
    forgotForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      const message = await send(forgotForm, '/auth/forgot', { email: forgotForm.elements.email.value.trim() });
      if (message) {
        forgotForm.hidden = true;
        showStatus(message, 'success');
      }
    });
  }
})();
