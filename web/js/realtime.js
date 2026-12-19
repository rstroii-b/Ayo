import { getToken } from './api.js';
import { API_BASE_URL } from './config.js';

let pusher = null;

/** Connexion Pusher partagée — les canaux privés s'authentifient avec le JWT de la session. */
export function realtimeClient() {
  if (pusher) return pusher;

  pusher = new Pusher('cd9a8b301fd688c698eb', {
    cluster: 'eu',
    authEndpoint: `${API_BASE_URL}/realtime/auth`,
    auth: { headers: { Authorization: `Bearer ${getToken()}` } },
  });

  return pusher;
}
