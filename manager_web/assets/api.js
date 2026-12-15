// Shared PHP API helper for the manager portal.
(function () {
  const baseUrl = (
    localStorage.getItem('smartmess_api_base') ||
    'https:' + '/' + '/' + 'smartmess-api-production.up.railway.app/api'
  ).replace(/\/$/, '');

  let token = localStorage.getItem('smartmess_api_token') || null;

  async function request(path, options = {}) {
    const response = await fetch(`${baseUrl}${path}`, {
      method: options.method || 'GET',
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...(options.headers || {}),
      },
      ...(options.body ? { body: JSON.stringify(options.body) } : {}),
    });

    const payload = response.status === 204 ? {} : await response.json();
    if (!response.ok) {
      const error = new Error(payload.error || `HTTP ${response.status}`);
      error.status = response.status;
      throw error;
    }
    return payload;
  }

  window.smartMessApi = {
    request,
    setToken(value) {
      token = value || null;
      if (token) localStorage.setItem('smartmess_api_token', token);
      else localStorage.removeItem('smartmess_api_token');
    },
    setBaseUrl(value) {
      localStorage.setItem('smartmess_api_base', value.replace(/\/$/, ''));
    },
  };
})();
