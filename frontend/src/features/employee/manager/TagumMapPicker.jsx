import { useEffect, useRef } from 'react'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'

const tagumMapCenter = [7.4478, 125.8078]
const tagumMapBounds = [[7.30, 125.68], [7.62, 125.98]]

export default function TagumMapPicker({ latitude, longitude, onPin }) {
  const elementRef = useRef(null)
  const mapRef = useRef(null)
  const markerRef = useRef(null)
  const onPinRef = useRef(onPin)
  const initialLatitudeRef = useRef(latitude)
  const initialLongitudeRef = useRef(longitude)

  useEffect(() => {
    onPinRef.current = onPin
  }, [onPin])

  useEffect(() => {
    if (!elementRef.current || mapRef.current) return undefined
    const map = L.map(elementRef.current, {
      maxBounds: tagumMapBounds,
      maxBoundsViscosity: 1,
      minZoom: 11,
    }).setView(
      initialLatitudeRef.current && initialLongitudeRef.current
        ? [Number(initialLatitudeRef.current), Number(initialLongitudeRef.current)]
        : tagumMapCenter,
      initialLatitudeRef.current && initialLongitudeRef.current ? 15 : 12,
    )
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap contributors',
      maxZoom: 19,
    }).addTo(map)
    map.on('click', (event) => onPinRef.current({ lat: event.latlng.lat.toFixed(6), lon: event.latlng.lng.toFixed(6) }))
    mapRef.current = map
    return () => {
      map.remove()
      mapRef.current = null
    }
  }, [])

  useEffect(() => {
    const map = mapRef.current
    if (!map || !latitude || !longitude) return
    const point = [Number(latitude), Number(longitude)]
    if (!markerRef.current) markerRef.current = L.circleMarker(point, {
      color: '#ed0808',
      fillColor: '#ed0808',
      fillOpacity: 0.9,
      radius: 9,
      weight: 3,
    }).addTo(map)
    else markerRef.current.setLatLng(point)
    map.panTo(point)
  }, [latitude, longitude])

  return <div className="tagum-map-picker" ref={elementRef} aria-label="Tagum City location map" />
}
