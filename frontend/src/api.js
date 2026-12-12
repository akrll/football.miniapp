export async function api(path, options = {}) {
  const csrf = document.cookie.split('; ').find(row => row.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=')
  const response = await fetch(path, {
    credentials: 'same-origin',
    ...options,
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(csrf ? { 'X-XSRF-TOKEN': decodeURIComponent(csrf) } : {}), ...options.headers },
    ...(options.body ? { body: JSON.stringify(options.body) } : {}),
  })
  const data = response.status === 204 ? null : await response.json()
  if (!response.ok) throw new Error(Object.values(data?.errors ?? {}).flat().join(' ') || data?.message || 'Ошибка запроса')
  return data
}
