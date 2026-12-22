import { useEffect, useState } from 'react'
import { ArrowLeft } from 'lucide-react'
import { Link } from 'react-router-dom'
import { api } from '../../../api/client.js'
import ProductCard from '../components/ProductCard.jsx'
import { productImageUrl } from '../productImageUrl.js'

const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

export default function ProductPage({ productId, onNavigate }) {
  const [product, setProduct] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    api.get(`/products/${productId}`)
      .then(({ data }) => {
        if (active) setProduct(data.product)
      })
      .catch((requestError) => {
        if (active) setError(requestError.response?.data?.message ?? 'This product could not be loaded.')
      })
    return () => { active = false }
  }, [productId])

  if (error) {
    return <main className="page"><section className="panel panel-pad"><p role="alert">{error}</p><Link className="button ghost" to="/menu">Back to menu</Link></section></main>
  }
  if (!product) {
    return <main className="page"><p role="status">Loading product…</p></main>
  }

  return (
    <main className="page">
      <p className="small-text"><Link className="text-button icon-text-button" to="/menu"><ArrowLeft aria-hidden="true" size={16} strokeWidth={1.9} /> Back to menu</Link></p>
      <section className="product-detail panel">
        {product.image_path
          ? <img className="product-detail-photo" src={productImageUrl(product.image_path)} alt={product.name} />
          : <div className="product-detail-photo product-photo-placeholder" role="img" aria-label={`${product.name} photo not yet added`}><span>MJ</span></div>}
        <div className="product-detail-copy">
          <span className="eyebrow">{product.category?.name ?? 'Freshly made'}</span>
          <h1>{product.name}</h1>
          <p className="subtitle">{product.description || 'Freshly prepared to order.'}</p>
          <strong className="price product-detail-price">{peso.format(Number(product.base_price))}</strong>
          <ProductCard compact loginReturnTo="/menu" product={product} onNavigate={onNavigate} />
        </div>
      </section>
    </main>
  )
}
