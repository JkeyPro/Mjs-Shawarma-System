import { useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import ProductCard from '../components/ProductCard.jsx'

export default function HomePage({ onNavigate }) {
  const [products, setProducts] = useState([])
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    api.get('/products', { params: { per_page: 6 } })
      .then(({ data }) => {
        if (active) setProducts(data.products.data)
      })
      .catch((requestError) => {
        if (active) setError(requestError.response?.data?.message ?? 'The menu could not be loaded.')
      })
    return () => { active = false }
  }, [])

  return (
    <main className="page">
      <section className="home-hero">
        <div className="hero-copy">
          <span className="eyebrow">Fresh off the grill</span>
          <h1>Your next bite.<br />Your new favorite.</h1>
          <p>Juicy shawarma, golden fries and a whole lot of flavor.</p>
          <button className="button" type="button" onClick={() => onNavigate('menu')}>
            Explore the menu →
          </button>
        </div>
        <div className="hero-photo" role="img" aria-label="Fresh shawarma wrap" />
      </section>
      <div className="section-head">
        <div>
          <h2>Our menu</h2>
          <span className="small-text muted">Browse freshly prepared favorites.</span>
        </div>
        <button className="text-button" type="button" onClick={() => onNavigate('menu')}>
          View menu →
        </button>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      {products.length
        ? <section className="product-grid">{products.map((product) => <ProductCard key={product.id} product={product} onNavigate={onNavigate} />)}</section>
        : !error && <section className="panel panel-pad"><p className="muted">The menu is being prepared. Please check back soon.</p></section>}
      <section className="promo-card">
        <div>
          <h3>Offers and promotions</h3>
          <p>Available promotions will appear here when configured.</p>
        </div>
      </section>
    </main>
  )
}
