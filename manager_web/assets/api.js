// Shared PHP API helper for the manager portal.
(function () {
  const baseUrl = (
    localStorage.getItem('smartmess_api_base') ||
    'https:' + '/' + '/' + 'smartmess-api-production.up.railway.app/api'
  ).replace(/\/$/, '');

  let token = localStorage.getItem('smartmess_api_token') || null;

  async function request(path, options = {}) {
    const method = options.method || 'GET';
    const response = await fetch(`${baseUrl}${path}`, {
      method,
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...(token && localStorage.getItem('smartmess_selected_mess_id')
          ? { 'X-Mess-Id': localStorage.getItem('smartmess_selected_mess_id') }
          : {}),
        ...(options.headers || {}),
      },
      ...(options.body !== undefined ? { body: JSON.stringify(options.body) } : {}),
    });

    let payload = {};
    if (response.status !== 204) {
      const responseText = await response.text();
      if (responseText.trim()) {
        try {
          payload = JSON.parse(responseText);
        } catch (_) {
          const preview = responseText
            .replace(/<br\s*\/?\s*>/gi, ' ')
            .replace(/<\/?[^>]+>/g, ' ')
            .replace(/&quot;/gi, '"')
            .replace(/&#039;|&#39;/gi, "'")
            .replace(/&amp;/gi, '&')
            .replace(/\s+/g, ' ')
            .trim()
            .slice(0, 350);
          const error = new Error(
            `${method} ${path} returned non-JSON (HTTP ${response.status}). ${preview || 'Empty response body.'}`
          );
          error.status = response.status;
          throw error;
        }
      }
    }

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
      if (token) {
        localStorage.setItem('smartmess_api_token', token);
      } else {
        localStorage.removeItem('smartmess_api_token');
        localStorage.removeItem('smartmess_selected_mess_id');
      }
    },
    setBaseUrl(value) {
      localStorage.setItem('smartmess_api_base', value.replace(/\/$/, ''));
    },
    setMessContext(value) {
      const messId = value == null ? '' : String(value).trim();
      if (messId) localStorage.setItem('smartmess_selected_mess_id', messId);
      else localStorage.removeItem('smartmess_selected_mess_id');
    },
  };
})();
