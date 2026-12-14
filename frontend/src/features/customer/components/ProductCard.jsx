import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Check, Plus } from 'lucide-react'
import { api } from '../../../api/client.js'
import { useAuth } from '../../../auth/useAuth.js'
import usePointerTilt from '../../../hooks/usePointerTilt.js'
import { announceCartUpdated } from '../cartEvents.js'
import { productImageUrl } from '../productImageUrl.js'

const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

export default function ProductCard({ product, onNavigate, onProductSelect, loginReturnTo = null, compact = false }) {
  const { user } = useAuth()
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const [added, setAdded] = useState(false)
  const requestInFlight = useRef(false)
  const feedbackTimeout = useRef(null)
  const tiltHandlers = usePointerTilt()

  useEffect(() => () => {
    if (feedbackTimeout.current !== null) clearTimeout(feedbackTimeout.current)
  }, [])

  const addToCart = async () => {
    if (!user) {
      onNavigate('login', loginReturnTo ? { returnTo: loginReturnTo } : undefined)
      return
    }
    if (!user.customer_profile) {
      setMessage('A customer account is required to use the cart. Sign out and sign in as a customer.')
      setAdded(false)
      return
    }

    if (requestInFlight.current) return
    if (feedbackTimeout.current !== null) clearTimeout(feedbackTimeout.current)
    feedbackTimeout.current = null
    requestInFlight.current = true
    setBusy(true)
    setMessage('')
    setAdded(false)
    try {
      await api.post('/cart/items', { product_id: product.id, quantity: 1 })
      setMessage('Added!')
      setAdded(true)
      announceCartUpdated({ productName: product.name })
      feedbackTimeout.current = window.setTimeout(() => {
        setAdded(false)
        setMessage('')
        feedbackTimeout.current = null
      }, 1800)
    } catch (error) {
      setMessage(error.response?.data?.message ?? 'This item could not be added right now.')
    } finally {
      requestInFlight.current = false
      setBusy(false)
    }
  }

  if (compact) {
    return (
      <div className="product-detail-cart">
        <button
          className={`button${added ? ' is-added' : ''}`}
          aria-busy={busy}
          disabled={busy}
          title="Add this product to your cart"
          onClick={addToCart}
          type="button"
        >
          {busy ? 'Adding…' : added ? 'Added!' : 'Add to cart'}
        </button>
        {message && <p className={`small-text cart-feedback${added ? ' is-success' : ''}`} role="status">{message}</p>}
      </div>
    )
  }

  return (
    <article className={`product-card${added ? ' product-card-added' : ''}`} {...tiltHandlers}>
      <Link
        to={onProductSelect ? '#' : `/menu/${product.id}`}
        aria-label={`View ${product.name}`}
        onClick={(event) => {
          if (!onProductSelect) return
          event.preventDefault()
          onProductSelect(product)
        }}
      >
        {product.image_path
          ? <img className="product-photo" src={productImageUrl(product.image_path)} alt={product.name} loading="lazy" decoding="async" />
          : <div className="product-photo product-photo-placeholder" role="img" aria-label={`${product.name} photo not yet added`}><span>MJ</span></div>}
      </Link>
      <p className="product-name">{product.name}</p>
      <p className="product-description">{product.description || product.category?.name || 'Freshly prepared to order.'}</p>
      <div className="product-buy">
        <span className="price">{peso.format(Number(product.base_price))}</span>
        <button
          className={`add-button${added ? ' is-added' : ''}`}
          aria-busy={busy}
          disabled={busy}
          title={added ? `${product.name} added to cart` : `Add ${product.name} to cart`}
          onClick={addToCart}
          type="button"
          aria-label={added ? `${product.name} added to cart` : `Add ${product.name} to cart`}
        >
          {busy ? '…' : added ? <Check aria-hidden="true" size={18} strokeWidth={2} /> : <Plus aria-hidden="true" size={18} strokeWidth={1.9} />}
        </button>
      </div>
      {message && <p className={`small-text cart-feedback${added ? ' is-success' : ''}`} role="status">{message}</p>}
    </article>
  )
}
