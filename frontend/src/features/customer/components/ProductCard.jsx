import { useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../../../api/client.js'
import { useAuth } from '../../../auth/useAuth.js'

const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

export default function ProductCard({ product, onNavigate, compact = false }) {
  const { user } = useAuth()
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)

  const addToCart = async () => {
    if (!user) {
      onNavigate('login')
      return
    }
    if (!user.customer_profile) {
      setMessage('A customer account is required to use the cart. Sign out and sign in as a customer.')
      return
    }

    if (compact) {
      return (
        <div>
          <button className="button" disabled={busy} onClick={addToCart} type="button">
            {busy ? 'Adding...' : 'Add to cart'}
          </button>
          {message && <p className="small-text muted" role="status">{message}</p>}
        </div>
      )
    }

    setBusy(true)
    setMessage('')
    try {
      await api.post('/cart/items', { product_id: product.id, quantity: 1 })
      setMessage('Added to your cart.')
    } catch (error) {
      setMessage(error.response?.data?.message ?? 'This item could not be added right now.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <article className="product-card">
      <Link to={`/menu/${product.id}`} aria-label={`View ${product.name}`}>
        {product.image_path
          ? <img className="product-photo" src={`/storage/${product.image_path}`} alt={product.name} />
          : <div className="product-photo product-photo-placeholder" role="img" aria-label={`${product.name} photo not yet added`}><span>MJ</span></div>}
      </Link>
      <p className="product-name">{product.name}</p>
      <p className="product-description">{product.description || product.category?.name || 'Freshly prepared to order.'}</p>
      <div className="product-buy">
        <span className="price">{peso.format(Number(product.base_price))}</span>
        <button className="add-button" disabled={busy} onClick={addToCart} type="button" aria-label={`Add ${product.name} to cart`}>
          {busy ? '…' : '+'}
        </button>
      </div>
      {message && <p className="small-text muted" role="status">{message}</p>}
    </article>
  )
}
