import { api } from './client.js'

function responseMessage(data) {
  if (data instanceof Blob) {
    return data.text()
      .then((text) => {
        try {
          return JSON.parse(text)?.message ?? null
        } catch {
          return null
        }
      })
      .catch(() => null)
  }

  return Promise.resolve(data?.message ?? null)
}

export async function downloadReceipt(orderId) {
  try {
    const response = await api.request({
      url: `/orders/${orderId}/receipt`,
      method: 'GET',
      responseType: 'blob',
      withCredentials: true,
    })
    const contentType = String(response.headers['content-type'] ?? '')

    if (contentType.includes('application/json')) {
      const message = await responseMessage(response.data)
      const error = new Error(message ?? 'The receipt could not be downloaded.')
      error.response = { data: { message: error.message } }
      throw error
    }

    const disposition = String(response.headers['content-disposition'] ?? '')
    const filename = disposition.match(/filename="?([^";]+)"?/i)?.[1]
      ?? `receipt-${orderId}.pdf`
    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  } catch (requestError) {
    const message = await responseMessage(requestError.response?.data)
    if (message) {
      requestError.response = { ...requestError.response, data: { message } }
    }
    throw requestError
  }
}
