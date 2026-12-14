import { useCallback, useEffect, useRef } from 'react'

export default function usePointerTilt(maxAngle = 4) {
  const boundsRef = useRef(null)
  const frameRef = useRef(null)
  const pendingRef = useRef(null)

  const onPointerEnter = useCallback((event) => {
    if (event.pointerType === 'mouse') {
      boundsRef.current = event.currentTarget.getBoundingClientRect()
    }
  }, [])

  const onPointerMove = useCallback((event) => {
    if (
      event.pointerType !== 'mouse'
      || window.matchMedia('(prefers-reduced-motion: reduce)').matches
    ) {
      return
    }

    const { currentTarget, clientX, clientY } = event
    const bounds = boundsRef.current ?? currentTarget.getBoundingClientRect()
    if (!bounds.width || !bounds.height) return

    const horizontalOffset = Math.max(-0.5, Math.min(0.5, (clientX - bounds.left) / bounds.width - 0.5))
    const verticalOffset = Math.max(-0.5, Math.min(0.5, (clientY - bounds.top) / bounds.height - 0.5))
    pendingRef.current = {
      element: currentTarget,
      tiltX: `${(-verticalOffset * maxAngle).toFixed(2)}deg`,
      tiltY: `${(horizontalOffset * maxAngle).toFixed(2)}deg`,
      shiftX: `${(-horizontalOffset * 3).toFixed(2)}px`,
      shiftY: `${(-verticalOffset * 3).toFixed(2)}px`,
    }

    if (frameRef.current !== null) return
    frameRef.current = requestAnimationFrame(() => {
      const pending = pendingRef.current
      frameRef.current = null
      if (!pending) return
      pending.element.style.setProperty('--tilt-x', pending.tiltX)
      pending.element.style.setProperty('--tilt-y', pending.tiltY)
      pending.element.style.setProperty('--image-shift-x', pending.shiftX)
      pending.element.style.setProperty('--image-shift-y', pending.shiftY)
    })
  }, [maxAngle])

  const onPointerLeave = useCallback((event) => {
    if (frameRef.current !== null) cancelAnimationFrame(frameRef.current)
    frameRef.current = null
    pendingRef.current = null
    boundsRef.current = null
    event.currentTarget.style.setProperty('--tilt-x', '0deg')
    event.currentTarget.style.setProperty('--tilt-y', '0deg')
    event.currentTarget.style.setProperty('--image-shift-x', '0px')
    event.currentTarget.style.setProperty('--image-shift-y', '0px')
  }, [])

  useEffect(() => () => {
    if (frameRef.current !== null) cancelAnimationFrame(frameRef.current)
  }, [])

  return {
    onPointerEnter,
    onPointerMove,
    onPointerLeave,
    onPointerCancel: onPointerLeave,
  }
}
