import { useEffect, useRef, useState } from 'react'
import { api } from '../../../api/client.js'
import { productImageUrl } from '../../customer/productImageUrl.js'
import { apiErrorMessage } from '../pos/posHelpers.js'
import './ManagerProductsPage.css'

const emptyProduct = () => ({
  id: null,
  sku: '',
  name: '',
  description: '',
  base_price: '',
  category_id: '',
  is_active: true,
  is_available: true,
  ingredients: [],
})

const emptyCatalog = { categories: [], ingredients: [], products: [] }

export default function ManagerProductsPage() {
  const [catalog, setCatalog] = useState(emptyCatalog)
  const [productForm, setProductForm] = useState(emptyProduct)
  const [categoryForm, setCategoryForm] = useState({ name: '' })
  const [ingredientForm, setIngredientForm] = useState({ code: '', name: '', unit: '' })
  const [imageFile, setImageFile] = useState(null)
  const [imagePreview, setImagePreview] = useState('')
  const [removeImage, setRemoveImage] = useState(false)
  const [loading, setLoading] = useState(true)
  const [savingProduct, setSavingProduct] = useState(false)
  const [deletingProductId, setDeletingProductId] = useState(null)
  const [savingCategory, setSavingCategory] = useState(false)
  const [savingIngredient, setSavingIngredient] = useState(false)
  const [importFile, setImportFile] = useState(null)
  const [importing, setImporting] = useState(false)
  const [importSummary, setImportSummary] = useState(null)
  const [deferIngredients, setDeferIngredients] = useState(true)
  const [catalogLoaded, setCatalogLoaded] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const imagePreviewUrl = useRef('')

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    api.get('/manager/products', { signal: controller.signal })
      .then(({ data }) => {
        if (active) {
          setCatalog(data)
          setCatalogLoaded(true)
        }
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Products could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
      controller.abort()
    }
  }, [])

  useEffect(() => () => {
    if (imagePreviewUrl.current) URL.revokeObjectURL(imagePreviewUrl.current)
  }, [])

  const reloadCatalog = async () => {
    const { data } = await api.get('/manager/products')
    setCatalog(data)
    setCatalogLoaded(true)
  }

  const refreshCatalog = async () => {
    setError('')
    try {
      await reloadCatalog()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The product catalog could not be refreshed.'))
    }
  }

  const selectImage = (file) => {
    if (imagePreviewUrl.current) URL.revokeObjectURL(imagePreviewUrl.current)
    if (file && file.size > 5 * 1024 * 1024) {
      imagePreviewUrl.current = ''
      setImageFile(null)
      setImagePreview('')
      setError('Product photos must be 5 MB or smaller. Choose a smaller image and try again.')
      return
    }
    imagePreviewUrl.current = file ? URL.createObjectURL(file) : ''
    setImageFile(file)
    setImagePreview(imagePreviewUrl.current)
    if (file) setError('')
  }

  const resetProductForm = () => {
    setProductForm(emptyProduct())
    selectImage(null)
    setRemoveImage(false)
  }

  const editProduct = (product) => {
    setProductForm({
      ...product,
      category_id: product.category_id ? String(product.category_id) : '',
      ingredients: product.ingredients.map((ingredient) => ({
        ingredient_id: String(ingredient.id),
        quantity_per_unit: ingredient.pivot.quantity_per_unit,
      })),
    })
    selectImage(null)
    setRemoveImage(false)
    setError('')
    setSuccess('')
    window.scrollTo({ top: 0, behavior: 'smooth' })
  }

  const updateProductField = (field, value) => {
    setProductForm((current) => ({ ...current, [field]: value }))
  }

  const updateRecipeLine = (index, field, value) => {
    setProductForm((current) => ({
      ...current,
      ingredients: current.ingredients.map((line, lineIndex) => (
        lineIndex === index ? { ...line, [field]: value } : line
      )),
    }))
  }

  const saveProduct = async (event) => {
    event.preventDefault()
    setError('')
    setSuccess('')
    setSavingProduct(true)

    const payload = new FormData()
    payload.append('sku', productForm.sku)
    payload.append('name', productForm.name)
    payload.append('description', productForm.description)
    payload.append('base_price', productForm.base_price)
    payload.append('category_id', productForm.category_id)
    payload.append('is_active', productForm.is_active ? '1' : '0')
    payload.append('is_available', productForm.is_available ? '1' : '0')
    productForm.ingredients.forEach((ingredient, index) => {
      payload.append(`ingredients[${index}][ingredient_id]`, ingredient.ingredient_id)
      payload.append(`ingredients[${index}][quantity_per_unit]`, ingredient.quantity_per_unit)
    })
    if (imageFile) payload.append('image', imageFile)
    if (removeImage) payload.append('remove_image', '1')
    if (productForm.id) payload.append('_method', 'PUT')

    try {
      const { data } = await api.post(
        productForm.id ? `/manager/products/${productForm.id}` : '/manager/products',
        payload,
      )
      setSuccess(data.message ?? 'Product saved.')
      resetProductForm()
      try {
        await reloadCatalog()
      } catch (requestError) {
        setError(`Product saved, but the list could not be refreshed: ${apiErrorMessage(requestError, 'Refresh failed.')}`)
      }
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The product could not be saved.'))
    } finally {
      setSavingProduct(false)
    }
  }

  const deleteProduct = async (product) => {
    if (!window.confirm(`Permanently delete ${product.name}? This cannot be undone.`)) return

    setError('')
    setSuccess('')
    setDeletingProductId(product.id)
    try {
      const { data } = await api.delete(`/manager/products/${product.id}`)
      setSuccess(data.message ?? 'Product deleted.')
      if (productForm.id === product.id) resetProductForm()
      await reloadCatalog()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The product could not be deleted.'))
    } finally {
      setDeletingProductId(null)
    }
  }

  const saveCategory = async (event) => {
    event.preventDefault()
    setError('')
    setSuccess('')
    setSavingCategory(true)
    try {
      const { data } = await api.post('/manager/product-categories', {
        name: categoryForm.name,
      })
      setCategoryForm({ name: '' })
      setSuccess(data.message ?? 'Category created.')
      try {
        await reloadCatalog()
      } catch (requestError) {
        setError(`Category created, but the list could not be refreshed: ${apiErrorMessage(requestError, 'Refresh failed.')}`)
      }
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The category could not be created.'))
    } finally {
      setSavingCategory(false)
    }
  }

  const saveIngredient = async (event) => {
    event.preventDefault()
    setError('')
    setSuccess('')
    setSavingIngredient(true)
    try {
      const { data } = await api.post('/manager/ingredients', ingredientForm)
      setIngredientForm({ code: '', name: '', unit: '' })
      setSuccess(data.message ?? 'Ingredient created.')
      try {
        await reloadCatalog()
      } catch (requestError) {
        setError(`Ingredient created, but the list could not be refreshed: ${apiErrorMessage(requestError, 'Refresh failed.')}`)
      }
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The ingredient could not be created.'))
    } finally {
      setSavingIngredient(false)
    }
  }

  const importProducts = async (event) => {
    event.preventDefault()
    if (!importFile) return

    setImporting(true)
    setImportSummary(null)
    setError('')
    const formData = new FormData()
    formData.append('file', importFile)
    if (deferIngredients) formData.append('defer_ingredients', '1')

    try {
      const { data: response } = await api.post('/manager/products/import', formData)
      setImportSummary(response.import)
      setImportFile(null)
      await reloadCatalog()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The product CSV could not be imported.'))
    } finally {
      setImporting(false)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading products…</p></section>
  }

  if (!catalogLoaded) {
    return (
      <section className="panel panel-pad">
        <p className="form-error" role="alert">{error || 'Products could not be loaded.'}</p>
        <button className="button" onClick={refreshCatalog} type="button">Try again</button>
      </section>
    )
  }

  return (
    <div className="manager-product-layout">
      {error && <p className="form-error" role="alert">{error}</p>}
      {success && <p className="form-success" role="status">{success}</p>}

      <section className="manager-product-guide panel panel-pad" aria-labelledby="products-guide-title">
        <div>
          <p className="eyebrow">Simple setup</p>
          <h2 id="products-guide-title">Set up your menu in 3 steps</h2>
          <p className="small-text muted">A product is what customers order. A recipe tells the kitchen which ingredients and quantities are used for one product.</p>
        </div>
        <ol className="manager-product-steps">
          <li><strong>Organize</strong><span>Create categories such as Shawarma or Drinks.</span></li>
          <li><strong>Stock</strong><span>Add ingredients using the same units as your inventory.</span></li>
          <li><strong>Build</strong><span>Create a product, then add its recipe ingredients.</span></li>
        </ol>
      </section>

      <div
        className={productForm.id ? 'manager-product-modal-backdrop' : 'manager-product-form-wrapper'}
        onClick={productForm.id ? resetProductForm : undefined}
      >
      <section
        aria-modal={productForm.id ? 'true' : undefined}
        className="manager-product-form-panel panel panel-pad"
        onClick={productForm.id ? (event) => event.stopPropagation() : undefined}
        role={productForm.id ? 'dialog' : undefined}
      >
        <div className="manager-product-heading">
          <div>
            <p className="eyebrow">Step 3 · Build your menu item</p>
            <h2>{productForm.id ? 'Edit product' : 'Add a product'}</h2>
            <p className="small-text muted">
              Enter the item customers will order, then add the ingredients used to make one serving.
            </p>
          </div>
          {productForm.id && (
            <div className="manager-product-modal-actions">
              <button className="button ghost small manager-product-delete-button" disabled={deletingProductId === productForm.id} onClick={() => deleteProduct(productForm)} type="button">
                {deletingProductId === productForm.id ? 'Deleting…' : 'Delete product'}
              </button>
              <button className="button ghost small" onClick={resetProductForm} type="button">Close editor</button>
            </div>
          )}
        </div>
        <form className="manager-form" onSubmit={saveProduct}>
          <div className="manager-form-grid">
            <label>
              SKU
              <input className="input" maxLength="64" onChange={(event) => updateProductField('sku', event.target.value)} required value={productForm.sku} />
            </label>
            <label>
              Product name
              <input className="input" maxLength="150" onChange={(event) => updateProductField('name', event.target.value)} required value={productForm.name} />
            </label>
            <label>
              Price (PHP)
              <input className="input" min="0.01" onChange={(event) => updateProductField('base_price', event.target.value)} required step="0.01" type="number" value={productForm.base_price} />
            </label>
            <label>
              Category
              <select className="input" onChange={(event) => updateProductField('category_id', event.target.value)} value={productForm.category_id}>
                <option value="">No category</option>
                {catalog.categories.map((category) => (
                  <option key={category.id} value={category.id}>{category.name}{!category.is_active ? ' (inactive)' : ''}</option>
                ))}
              </select>
            </label>
          </div>
          <label>
            Description
            <textarea className="input" maxLength="5000" onChange={(event) => updateProductField('description', event.target.value)} rows="3" value={productForm.description ?? ''} />
          </label>

          <fieldset className="manager-product-recipe">
            <legend>Recipe · ingredients for one product</legend>
            <p className="small-text muted">Choose an ingredient and enter how much is used for one serving. Use the unit shown beside each ingredient.</p>
            {productForm.ingredients.map((line, index) => (
              <div className="manager-product-recipe-row" key={`recipe-${index}`}>
                <label>
                  Ingredient
                  <select
                    className="input"
                    onChange={(event) => updateRecipeLine(index, 'ingredient_id', event.target.value)}
                    required
                    value={line.ingredient_id}
                  >
                    <option value="">Choose ingredient</option>
                    {catalog.ingredients.map((ingredient) => (
                      <option disabled={!ingredient.is_active} key={ingredient.id} value={ingredient.id}>
                        {ingredient.name} ({ingredient.unit}){!ingredient.is_active ? ' — inactive' : ''}
                      </option>
                    ))}
                  </select>
                </label>
                <label>
                    Quantity for 1 product
                  <input
                    className="input"
                    min="0.000001"
                    onChange={(event) => updateRecipeLine(index, 'quantity_per_unit', event.target.value)}
                    required
                    step="0.000001"
                    type="number"
                    value={line.quantity_per_unit}
                  />
                </label>
                <button
                  aria-label="Remove recipe ingredient"
                  className="button ghost small"
                  onClick={() => setProductForm((current) => ({
                    ...current,
                    ingredients: current.ingredients.filter((_, lineIndex) => lineIndex !== index),
                  }))}
                  type="button"
                >
                  Remove
                </button>
              </div>
            ))}
            <button
              className="button ghost small"
              onClick={() => setProductForm((current) => ({
                ...current,
                ingredients: [...current.ingredients, { ingredient_id: '', quantity_per_unit: '' }],
              }))}
              type="button"
            >
              Add ingredient to recipe
            </button>
            {catalog.ingredients.length === 0 && (
              <p className="small-text muted">Create an ingredient below before adding a product recipe.</p>
            )}
          </fieldset>

          <div className="manager-product-image-fields">
            <label>
              Product photo (JPEG, PNG, or WebP; up to 5 MB)
              <input
                accept="image/jpeg,image/png,image/webp"
                className="input"
                onChange={(event) => {
                  selectImage(event.target.files?.[0] ?? null)
                  setRemoveImage(false)
                }}
                type="file"
              />
            </label>
            {productForm.image_path && !imageFile && (
              <label className="manager-product-remove-image">
                <input checked={removeImage} onChange={(event) => setRemoveImage(event.target.checked)} type="checkbox" />
                Remove current photo
              </label>
            )}
            {imagePreview && <img className="manager-product-preview" src={imagePreview} alt="Selected product preview" />}
            {!imagePreview && productForm.image_path && !removeImage && (
              <img className="manager-product-preview" src={productImageUrl(productForm.image_path)} alt={`${productForm.name} current photo`} />
            )}
          </div>

          <div className="manager-product-toggles">
            <label className="manager-product-toggle">
              <input checked={productForm.is_active} onChange={(event) => updateProductField('is_active', event.target.checked)} type="checkbox" />
              Active
            </label>
            <label className="manager-product-toggle">
              <input checked={productForm.is_available} onChange={(event) => updateProductField('is_available', event.target.checked)} type="checkbox" />
              Available to customers and POS
            </label>
          </div>
          <button className="button" disabled={savingProduct || catalog.ingredients.length === 0} type="submit">
            {savingProduct ? 'Saving…' : productForm.id ? 'Save product and recipe' : 'Create product and recipe'}
          </button>
          {catalog.ingredients.length === 0 && (
            <p className="small-text muted">Add at least one ingredient in Step 2 before saving a product.</p>
          )}
        </form>
      </section>
      </div>

      <div className="manager-product-setup-grid">
        <section className="panel panel-pad">
          <p className="eyebrow">Step 1 · Organize</p>
          <h2>Create a category</h2>
          <p className="small-text muted">Categories help customers and cashiers find products quickly.</p>
          <form className="manager-form" onSubmit={saveCategory}>
            <label>
              Category name
              <input className="input" maxLength="100" onChange={(event) => setCategoryForm((current) => ({ ...current, name: event.target.value }))} required value={categoryForm.name} />
            </label>
            <button className="button" disabled={savingCategory} type="submit">{savingCategory ? 'Saving…' : 'Add category'}</button>
          </form>
          <ul className="manager-product-master-list">
            {catalog.categories.map((category) => <li key={category.id}>{category.name}</li>)}
          </ul>
        </section>

        <section className="panel panel-pad">
          <p className="eyebrow">Step 2 · Stock</p>
          <h2>Create an ingredient</h2>
          <p className="small-text muted">Use the same unit you will use when receiving stock, such as g, ml, or pcs.</p>
          <form className="manager-form" onSubmit={saveIngredient}>
            <div className="manager-form-grid">
              <label>
                Ingredient code
                <input className="input" maxLength="64" onChange={(event) => setIngredientForm((current) => ({ ...current, code: event.target.value }))} required value={ingredientForm.code} />
              </label>
              <label>
                Ingredient name
                <input className="input" maxLength="150" onChange={(event) => setIngredientForm((current) => ({ ...current, name: event.target.value }))} required value={ingredientForm.name} />
              </label>
              <label>
                Unit
                <input className="input" maxLength="32" onChange={(event) => setIngredientForm((current) => ({ ...current, unit: event.target.value }))} placeholder="g, ml, pcs…" required value={ingredientForm.unit} />
              </label>
            </div>
            <button className="button" disabled={savingIngredient} type="submit">{savingIngredient ? 'Saving…' : 'Add ingredient'}</button>
          </form>
          <ul className="manager-product-master-list">
            {catalog.ingredients.map((ingredient) => (
              <li key={ingredient.id}>{ingredient.name} <span>{ingredient.code} · {ingredient.unit}</span></li>
            ))}
          </ul>
        </section>
      </div>

      <section className="panel panel-pad manager-product-import-panel">
        <div className="row manager-page-head">
          <div>
            <p className="eyebrow">Catalog tools</p>
            <h2>Product import CSV</h2>
          </div>
          <a className="button ghost small" download href="/api/manager/products/export">CSV</a>
        </div>
        <p className="small-text muted">
          Download the current catalog, edit it, then import it. Valid rows are applied; invalid rows are skipped and listed below.
        </p>
        <form className="manager-import-form" onSubmit={importProducts}>
          <input
            accept=".csv,text/csv,text/plain"
            className="input"
            onChange={(event) => setImportFile(event.target.files?.[0] ?? null)}
            type="file"
          />
          <button className="button small" disabled={!importFile || importing} type="submit">
            {importing ? 'Importing…' : 'Import CSV'}
          </button>
        </form>
        <label className="manager-product-import-defer">
          <input checked={deferIngredients} onChange={(event) => setDeferIngredients(event.target.checked)} type="checkbox" />
          Import rows with missing ingredients as inactive drafts
        </label>
        {deferIngredients && <p className="small-text muted">Drafts cannot be ordered or used in POS until you add their ingredients and activate them.</p>}
        {importSummary && (
          <div className="manager-import-summary" role="status">
            <p><strong>{importSummary.created} created</strong> · <strong>{importSummary.updated} updated</strong> · <strong>{importSummary.drafted ?? 0} drafts</strong> · <strong>{importSummary.skipped} skipped</strong> of {importSummary.rows_seen} data rows.</p>
            {importSummary.issues?.length > 0 && (
              <ul>
                {importSummary.issues.slice(0, 8).map((issue) => <li key={`${issue.row}-${issue.message}`}>Row {issue.row}: {issue.message}</li>)}
              </ul>
            )}
            {importSummary.issues?.length > 8 && <p className="small-text muted">Only the first 8 issues are shown.</p>}
          </div>
        )}
      </section>

      <section className="manager-product-list-panel panel panel-pad">
        <div className="manager-product-heading">
          <div>
            <h2>Products</h2>
            <p className="small-text muted">{catalog.products.length} product{catalog.products.length === 1 ? '' : 's'} configured</p>
          </div>
          <button className="button ghost small" onClick={refreshCatalog} type="button">Refresh list</button>
        </div>
        {catalog.products.length === 0
          ? <p className="muted">No products yet. Create ingredients, add a recipe, and then create your first product.</p>
          : (
            <div className="manager-product-list">
              {catalog.products.map((product) => (
                <article
                  aria-label={`Edit ${product.name}`}
                  className="manager-product-card"
                  key={product.id}
                  onClick={() => editProduct(product)}
                  onKeyDown={(event) => {
                    if (event.key === 'Enter' || event.key === ' ') editProduct(product)
                  }}
                  role="button"
                  tabIndex="0"
                >
                  {product.image_path
                    ? <img className="manager-product-thumbnail" src={productImageUrl(product.image_path)} alt="" loading="lazy" decoding="async" />
                    : <div className="manager-product-thumbnail manager-product-no-image" aria-hidden="true">MJ</div>}
                  <div className="manager-product-card-copy">
                    <div className="manager-product-heading">
                      <div>
                        <h3>{product.name}</h3>
                        <p className="small-text muted">{product.sku} · {product.category?.name ?? 'Uncategorized'} · PHP {Number(product.base_price).toFixed(2)}</p>
                      </div>
                      <div className="manager-product-card-actions">
                        <button className="button ghost small" onClick={(event) => { event.stopPropagation(); editProduct(product) }} type="button">Edit</button>
                        <button
                          className="button ghost small manager-product-delete-button"
                          disabled={deletingProductId === product.id}
                          onClick={(event) => { event.stopPropagation(); deleteProduct(product) }}
                          type="button"
                        >
                          {deletingProductId === product.id ? 'Deleting…' : 'Delete'}
                        </button>
                      </div>
                    </div>
                    <p className="small-text">{product.is_active ? 'Active' : 'Inactive'} · {product.is_available ? 'Available to customers and POS' : 'Unavailable'}</p>
                    <p className="small-text muted">
                      Recipe: {product.ingredients.length
                        ? product.ingredients.map((ingredient) => `${ingredient.name} ${ingredient.pivot.quantity_per_unit} ${ingredient.unit}`).join(' · ')
                        : 'No ingredients'}
                    </p>
                  </div>
                </article>
              ))}
            </div>
          )}
      </section>
    </div>
  )
}
