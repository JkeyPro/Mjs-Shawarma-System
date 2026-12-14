import { useEffect, useMemo, useState } from 'react'
import { Check, MapPin, Search, Star, X } from 'lucide-react'
import { api } from '../../../api/client.js'
import TagumMapPicker from '../../employee/manager/TagumMapPicker.jsx'

const emptyDraft = (mobileNumber = '') => ({
  label: '',
  contactNumber: mobileNumber,
  houseNumber: '',
  street: '',
  purok: '',
  barangayId: '',
  landmark: '',
  instructions: '',
  latitude: '',
  longitude: '',
  mapPinConfirmed: false,
  isDefault: false,
})

export default function CheckoutAddressModal({
  addresses,
  barangays,
  selectedAddressId,
  mobileNumber,
  onSelect,
  onAddressesChange,
  onClose,
}) {
  const [search, setSearch] = useState('')
  const [adding, setAdding] = useState(() => addresses.length === 0)
  const [draft, setDraft] = useState(() => emptyDraft(mobileNumber))
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    const handleKeyDown = (event) => {
      if (event.key === 'Escape' && !busy) onClose()
    }
    window.addEventListener('keydown', handleKeyDown)
    return () => window.removeEventListener('keydown', handleKeyDown)
  }, [busy, onClose])

  const filteredAddresses = useMemo(() => {
    const terms = search.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean)
    if (!terms.length) return addresses
    return addresses.filter((address) => {
      const searchable = [
        address.label,
        address.full_address,
        address.barangay?.name,
        address.landmark,
        address.delivery_instructions,
        address.recipient_mobile_number,
      ].filter(Boolean).join(' ').toLocaleLowerCase()
      return terms.every((term) => searchable.includes(term))
    })
  }, [addresses, search])

  const updateDraft = (field, value) => {
    setDraft((current) => ({ ...current, [field]: value }))
  }

  const fullAddress = [draft.houseNumber, draft.street, draft.purok]
    .map((part) => part.trim())
    .filter(Boolean)
    .join(', ')
  const saveAddress = async (event) => {
    event.preventDefault()
    if (!fullAddress || !draft.barangayId) {
      setError('Enter a street or house/building number and select a barangay.')
      return
    }

    setBusy(true)
    setError('')
    try {
      const payload = {
        label: draft.label.trim() || null,
        recipient_mobile_number: draft.contactNumber.trim(),
        full_address: fullAddress,
        barangay_id: Number(draft.barangayId),
        landmark: draft.landmark.trim() || null,
        delivery_instructions: draft.instructions.trim() || null,
         latitude: draft.latitude ? Number(draft.latitude) : null,
         longitude: draft.longitude ? Number(draft.longitude) : null,
         map_pin_confirmed: draft.mapPinConfirmed,
        is_default: draft.isDefault,
      }
      const { data } = await api.post('/addresses', payload)
      const updatedAddresses = draft.isDefault
        ? addresses.map((address) => ({ ...address, is_default: false }))
        : addresses
      const nextAddresses = [...updatedAddresses, data.address]
      onAddressesChange(nextAddresses)
      onSelect(String(data.address.id))
      onClose()
    } catch (requestError) {
      setError(
        requestError.response?.data?.message
        ?? Object.values(requestError.response?.data?.errors ?? {})[0]?.[0]
        ?? 'The address could not be saved.',
      )
    } finally {
      setBusy(false)
    }
  }

  const setDefault = async (addressId) => {
    setBusy(true)
    setError('')
    try {
      const { data } = await api.patch(`/addresses/${addressId}/default`)
      onAddressesChange(addresses.map((address) => ({
        ...address,
        is_default: Number(address.id) === Number(data.address.id),
      })))
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'The default address could not be changed.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="checkout-address-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) onClose() }}>
      <section aria-labelledby="checkout-address-title" aria-modal="true" className="checkout-address-modal" role="dialog">
        <header className="checkout-address-modal-head">
          <div>
            <span className="checkout-address-eyebrow">DELIVERY</span>
            <h2 id="checkout-address-title">{adding ? 'Add a new address' : 'Choose delivery address'}</h2>
            <p>{adding ? 'We use your account name for the recipient.' : 'Search saved addresses or add another delivery location.'}</p>
          </div>
          <button aria-label="Close address dialog" className="checkout-icon-button" disabled={busy} onClick={onClose} type="button"><X size={20} /></button>
        </header>

        {error && <p className="form-error checkout-modal-error" role="alert">{error}</p>}

        {!adding ? (
          <>
            <label className="checkout-address-search">
              <Search aria-hidden="true" size={18} />
              <input autoFocus onChange={(event) => setSearch(event.target.value)} placeholder="Search barangay, street, purok, landmark..." value={search} />
            </label>
            <div className="checkout-saved-addresses">
              {filteredAddresses.length ? filteredAddresses.map((address) => (
                <article className={`checkout-saved-address${String(address.id) === selectedAddressId ? ' selected' : ''}`} key={address.id}>
                  <div className="checkout-saved-address-copy">
                    <div className="checkout-address-title-row">
                      <MapPin aria-hidden="true" size={17} />
                      <strong>{address.label || address.full_address}</strong>
                      {address.is_default && <span className="checkout-default-pill">Default</span>}
                      {String(address.id) === selectedAddressId && <Check aria-label="Currently selected" className="checkout-selected-check" size={18} />}
                    </div>
                    <p>{address.full_address}, {address.barangay?.name}, Tagum City</p>
                    {address.landmark && <small>Near {address.landmark}</small>}
                    <small>{address.recipient_mobile_number}</small>
                  </div>
                  <div className="checkout-address-actions">
                    <button className="button small" disabled={busy} onClick={() => onSelect(String(address.id))} type="button">
                      {String(address.id) === selectedAddressId ? 'Selected' : 'Select address'}
                    </button>
                    {!address.is_default && (
                      <button aria-label={`Set ${address.label || address.full_address} as default`} className="checkout-default-button" disabled={busy} onClick={() => setDefault(address.id)} type="button">
                        <Star aria-hidden="true" size={15} /> Set as default
                      </button>
                    )}
                  </div>
                </article>
              )) : <p className="checkout-address-empty">{addresses.length ? 'No saved address matches that search.' : 'No saved addresses yet. Add one to continue.'}</p>}
            </div>
            <footer className="checkout-address-modal-foot">
              <button className="button ghost" onClick={onClose} type="button">Cancel</button>
              <button className="button" onClick={() => { setAdding(true); setError('') }} type="button">Add new address</button>
            </footer>
          </>
        ) : (
          <form className="checkout-address-form" onSubmit={saveAddress}>
            <div className="checkout-address-fields">
              <label>Address label <span>(optional)</span><input className="input" maxLength="64" onChange={(event) => updateDraft('label', event.target.value)} placeholder="Home, work..." value={draft.label} /></label>
              <label>Contact number<input autoComplete="tel" className="input" onChange={(event) => updateDraft('contactNumber', event.target.value)} required value={draft.contactNumber} /></label>
              <label>House / building number<input className="input" onChange={(event) => updateDraft('houseNumber', event.target.value)} placeholder="e.g. 24 or MJ Building" value={draft.houseNumber} /></label>
              <label>Street<input className="input" onChange={(event) => updateDraft('street', event.target.value)} required value={draft.street} /></label>
              <label>Purok / sitio <span>(optional)</span><input className="input" onChange={(event) => updateDraft('purok', event.target.value)} value={draft.purok} /></label>
              <label>Barangay<select className="select" onChange={(event) => updateDraft('barangayId', event.target.value)} required value={draft.barangayId}><option value="">Select a barangay</option>{barangays.map((barangay) => <option key={barangay.id} value={barangay.id}>{barangay.name}</option>)}</select></label>
              <label>City<input className="input" readOnly value="Tagum City" /></label>
              <label>Province<input className="input" readOnly value="Davao del Norte" /></label>
              <label>Landmark <span>(optional)</span><input className="input" onChange={(event) => updateDraft('landmark', event.target.value)} value={draft.landmark} /></label>
              <label className="checkout-address-wide">Delivery instructions <span>(optional)</span><textarea className="textarea" onChange={(event) => updateDraft('instructions', event.target.value)} rows="2" value={draft.instructions} /></label>
            </div>

            <div className="checkout-address-map-section">
              <div>
                <strong>Exact map pin <span>(optional)</span></strong>
                <p className="small-text muted">A pin improves routing accuracy. Without one, checkout uses the verified representative point for your barangay when available.</p>
              </div>
              <TagumMapPicker
                latitude={draft.latitude}
                longitude={draft.longitude}
                onPin={({ lat, lon }) => setDraft((current) => ({
                  ...current,
                  latitude: String(lat),
                  longitude: String(lon),
                  mapPinConfirmed: true,
                }))}
              />
              {draft.latitude && <p className="small-text muted" role="status">Map pin selected: {draft.latitude}, {draft.longitude}</p>}
            </div>

            <label className="checkout-set-default"><input checked={draft.isDefault} onChange={(event) => updateDraft('isDefault', event.target.checked)} type="checkbox" />Set as my default address</label>
            <footer className="checkout-address-modal-foot">
              <button className="button ghost" disabled={busy} onClick={onClose} type="button">Cancel</button>
              <button className="button" disabled={busy} type="submit">{busy ? 'Saving...' : 'Save address'}</button>
            </footer>
          </form>
        )}
      </section>
    </div>
  )
}
