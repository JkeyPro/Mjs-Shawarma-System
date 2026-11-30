import { useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import ProductCard from '../components/ProductCard.jsx'

export default function MenuPage({ onNavigate }) {
  const [categories, setCategories] = useState([])
  const [products, setProducts] = useState([])
  const [categoryId, setCategoryId] = useState('')
  const [search, setSearch] = useState('')
  const [error, setError] = useState('')

  useEffect(() => {
    api.get('/products/categories')
      .then(({ data }) => setCategories(data.categories))
      .catch((requestError) => setError(requestError.response?.data?.message ?? 'Categories could not be loaded.'))
  }, [])

  useEffect(() => {
    let active = true
    api.get('/products', { params: { ...(categoryId ? { category_id: categoryId } : {}), ...(search ? { search } : {}) } })
      .then(({ data }) => {
        if (active) setProducts(data.products.data)
      })
      .catch((requestError) => {
        if (active) setError(requestError.response?.data?.message ?? 'The menu could not be loaded.')
      })
    return () => { active = false }
  }, [categoryId, search])

  return (
    <main className="page">
      <div className="page-heading">
        <div>
          <h1>Good food. Great choices.</h1>
          <p className="subtitle">Choose something freshly prepared for you.</p>
        </div>
        <label className="searchbox">
          <span className="sr-only">Search menu</span>
          <input className="input" onChange={(event) => setSearch(event.target.value)} placeholder="Search the menu" type="search" value={search} />
        </label>
      </div>
      <div className="category-row" aria-label="Product categories">
        <button className={`category-button ${categoryId === '' ? 'active' : ''}`} onClick={() => setCategoryId('')} type="button">All</button>
        {categories.map((category) => (
          <button className={`category-button ${String(category.id) === categoryId ? 'active' : ''}`} key={category.id} onClick={() => setCategoryId(String(category.id))} type="button">
            {category.name}
          </button>
        ))}
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      {products.length
        ? <section className="product-grid">{products.map((product) => <ProductCard key={product.id} product={product} onNavigate={onNavigate} />)}</section>
        : !error && <section className="panel panel-pad"><p className="muted">No matching products are available.</p></section>}
    </main>
  )
}
