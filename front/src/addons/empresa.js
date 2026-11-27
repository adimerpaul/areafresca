const imgBase = (import.meta.env.VITE_API_BACK || '').replace(/\/api\/?$/, '')

export function companyData () {
  let data = {}
  try {
    data = JSON.parse(localStorage.getItem('empresaAreaFresca') || '{}') || {}
  } catch {
    data = {}
  }
  // El caché puede no tener logo_url todavía (primera carga, /configuracion aún sin responder):
  // se arma desde `logo` o se usa el logo local de Area Fresca, nunca el de otro proyecto.
  if (!data.logo_url) {
    data.logo_url = data.logo ? `${imgBase}/images/${data.logo}` : `${window.location.origin}/areafresca-logo.webp`
  }
  return data
}
