import { useEffect, useState } from 'react'
import { X } from 'lucide-react'
import { api } from '../../../api/client.js'
import useDebouncedValue from '../../../hooks/useDebouncedValue.js'
import ProductCard from '../components/ProductCard.jsx'
import { productImageUrl } from '../productImageUrl.js'

export default function MenuPage({ onNavigate }) {
  const [categories, setCategories] = useState([])
  const [products, setProducts] = useState([])
  const [categoryId, setCategoryId] = useState('')
  const [search, setSearch] = useState('')
  const searchTerm = search.trim()
  const debouncedSearch = useDebouncedValue(searchTerm)
  const [page, setPage] = useState(1)
  const [pagination, setPagination] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [loading, setLoading] = useState(true)
  const [categoryError, setCategoryError] = useState('')
  const [error, setError] = useState('')
  const [retryKey, setRetryKey] = useState(0)
  const [selectedProduct, setSelectedProduct] = useState(null)

  const selectCategory = (nextCategoryId) => {
    if (categoryId === nextCategoryId) return
    setError('')
    setLoading(true)
    setCategoryId(nextCategoryId)
    setPage(1)
  }

  useEffect(() => {
    api.get('/products/categories')
      .then(({ data }) => setCategories(data.categories))
      .catch((requestError) => setCategoryError(requestError.response?.data?.message ?? 'Categories could not be loaded.'))
  }, [])

  useEffect(() => {
    if (searchTerm !== debouncedSearch) return undefined

    const controller = new AbortController()
    api.get('/products', {
      params: {
        ...(categoryId ? { category_id: categoryId } : {}),
        ...(debouncedSearch ? { search: debouncedSearch } : {}),
        page,
      },
      signal: controller.signal,
    })
      .then(({ data }) => {
        if (controller.signal.aborted) return
        setProducts(data.products.data)
        setPagination({
          current_page: data.products.current_page,
          last_page: data.products.last_page,
          total: data.products.total,
        })
      })
      .catch((requestError) => {
        if (!controller.signal.aborted) setError(requestError.response?.data?.message ?? 'The menu could not be loaded.')
      })
      .finally(() => {
        if (!controller.signal.aborted) setLoading(false)
      })
    return () => controller.abort()
  }, [categoryId, searchTerm, debouncedSearch, page, retryKey])

  return (
    <main className="page storefront-menu">
      <div className="page-heading menu-heading" data-scroll-reveal>
        <div>
          <span className="eyebrow">The MJ's menu</span>
          <h1>Good food. Great choices.</h1>
          <p className="subtitle">Choose something freshly prepared for you.</p>
        </div>
        <label className="searchbox">
          <span className="sr-only">Search menu</span>
          <input
            className="input"
            onChange={(event) => {
              const nextSearch = event.target.value
              setError('')
              if (nextSearch.trim() !== searchTerm) setLoading(true)
              setSearch(nextSearch)
              setPage(1)
            }}
            placeholder="Search the menu"
            type="search"
            value={search}
          />
        </label>
      </div>
      <div className="category-row" data-scroll-reveal aria-label="Product categories" role="group">
        <button className={`category-button ${categoryId === '' ? 'active' : ''}`} onClick={() => selectCategory('')} type="button">All</button>
        {categories.map((category) => (
          <button className={`category-button ${String(category.id) === categoryId ? 'active' : ''}`} key={category.id} onClick={() => selectCategory(String(category.id))} type="button">
            {category.name}
          </button>
        ))}
      </div>
      {!loading && !error && (
        <p className="menu-result-meta" aria-live="polite">
          {pagination.total} {pagination.total === 1 ? 'item' : 'items'}
        </p>
      )}
      {categoryError && <p className="form-error" role="alert">{categoryError}</p>}
      {error && (
        <div className="storefront-error" role="alert">
          <p>{error}</p>
          <button className="text-button" onClick={() => { setError(''); setLoading(true); setRetryKey((current) => current + 1) }} type="button">Try again</button>
        </div>
      )}
      {loading
        ? (
          <section className="product-grid menu-product-grid" aria-label="Loading products" aria-busy="true">
            <span className="sr-only" role="status">Loading products…</span>
            {Array.from({ length: 9 }, (_, index) => (
              <div className="skeleton-card" key={index}>
                <span className="loading-skeleton skeleton-photo" />
                <span className="loading-skeleton skeleton-line" />
                <span className="loading-skeleton skeleton-line short" />
                <span className="loading-skeleton skeleton-button" />
              </div>
            ))}
          </section>
        )
        : !error && products.length
          ? <section className="product-grid menu-product-grid">{products.map((product) => <ProductCard key={product.id} product={product} loginReturnTo="/menu" onNavigate={onNavigate} onProductSelect={setSelectedProduct} />)}</section>
          : !error && <section className="panel panel-pad home-empty"><h3>No matching items</h3><p className="muted">Try another search or category.</p></section>}
      {pagination.last_page > 1 && (
        <div className="row" aria-label="Menu pages">
          <span className="small-text muted">Page {pagination.current_page} of {pagination.last_page} · {pagination.total} products</span>
          <button className="button ghost small" disabled={loading || page <= 1} onClick={() => { setError(''); setLoading(true); setPage((current) => current - 1) }} type="button">Previous</button>
          <button className="button ghost small" disabled={loading || page >= pagination.last_page} onClick={() => { setError(''); setLoading(true); setPage((current) => current + 1) }} type="button">Next</button>
        </div>
      )}
      {selectedProduct && (
        <ProductQuickView product={selectedProduct} onClose={() => setSelectedProduct(null)} onNavigate={onNavigate} />
      )}
    </main>
  )
}

function ProductQuickView({ product, onClose, onNavigate }) {
  useEffect(() => {
    const handleKeyDown = (event) => {
      if (event.key === 'Escape') onClose()
    }
    window.addEventListener('keydown', handleKeyDown)
    return () => window.removeEventListener('keydown', handleKeyDown)
  }, [onClose])

  return (
    <div className="product-quick-view-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}>
      <section aria-labelledby="product-quick-view-title" aria-modal="true" className="product-quick-view panel" role="dialog">
        <button aria-label="Close product details" className="icon-button product-quick-view-close" onClick={onClose} type="button"><X size={20} /></button>
        {product.image_path
          ? <img className="product-detail-photo" src={productImageUrl(product.image_path)} alt={product.name} />
          : <div className="product-detail-photo product-photo-placeholder" role="img" aria-label={`${product.name} photo not yet added`}><span>MJ</span></div>}
        <div className="product-detail-copy">
          <span className="eyebrow">{product.category?.name ?? 'Freshly made'}</span>
          <h2 id="product-quick-view-title">{product.name}</h2>
          <p className="subtitle">{product.description || 'Freshly prepared to order.'}</p>
          <strong className="price product-detail-price">{peso.format(Number(product.base_price))}</strong>
          <ProductCard compact loginReturnTo="/menu" product={product} onNavigate={onNavigate} />
        </div>
      </section>
    </div>
  )
}
