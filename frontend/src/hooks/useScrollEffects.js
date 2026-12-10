import { useEffect } from 'react'

const revealSelector = '[data-scroll-reveal]'
const parallaxSelector = '[data-scroll-parallax]'
const effectSelector = `${revealSelector}, ${parallaxSelector}`

export default function useScrollEffects(rootRef) {
  useEffect(() => {
    const root = rootRef.current
    const motionPreference = window.matchMedia('(prefers-reduced-motion: reduce)')
    if (!root || motionPreference.matches || !('IntersectionObserver' in window)) return

    const observed = new WeakSet()
    const parallaxTargets = new Set()
    const revealObserver = new IntersectionObserver((entries) => {
      entries.forEach(({ isIntersecting, target }) => {
        if (!isIntersecting) return
        target.classList.add('is-visible')
        revealObserver.unobserve(target)
      })
    }, { threshold: 0.08, rootMargin: '0px 0px -24px 0px' })

    const observeElement = (element) => {
      if (element.matches(revealSelector) && !observed.has(element)) {
        observed.add(element)
        revealObserver.observe(element)
      }
      if (element.matches(parallaxSelector)) parallaxTargets.add(element)
    }

    const observeTree = (node) => {
      if (!(node instanceof Element)) return
      observeElement(node)
      node.querySelectorAll(effectSelector).forEach(observeElement)
    }

    let frameId = null
    const updateParallax = () => {
      frameId = null
      if (motionPreference.matches) return

      const viewportHeight = window.innerHeight || 1
      parallaxTargets.forEach((element) => {
        if (!element.isConnected) {
          parallaxTargets.delete(element)
          return
        }

        const bounds = element.getBoundingClientRect()
        if (bounds.bottom < 0 || bounds.top > viewportHeight) return

        const speed = Number(element.dataset.scrollParallax)
        if (!Number.isFinite(speed) || speed <= 0) return

        const range = (viewportHeight + bounds.height) / 2
        const progress = (bounds.top + bounds.height / 2 - viewportHeight / 2) / range
        const shift = -Math.max(-1, Math.min(1, progress)) * speed
        element.style.setProperty('--scroll-shift', `${shift.toFixed(2)}px`)
      })
    }

    const scheduleParallax = () => {
      if (frameId !== null) return
      frameId = window.requestAnimationFrame(updateParallax)
    }

    const mutationObserver = new MutationObserver((mutations) => {
      mutations.forEach(({ addedNodes }) => {
        addedNodes.forEach(observeTree)
      })
      scheduleParallax()
    })

    root.classList.add('has-scroll-effects')
    observeTree(root)
    mutationObserver.observe(root, { childList: true, subtree: true })
    window.addEventListener('scroll', scheduleParallax, { passive: true })
    window.addEventListener('resize', scheduleParallax)
    motionPreference.addEventListener('change', scheduleParallax)
    scheduleParallax()

    return () => {
      if (frameId !== null) window.cancelAnimationFrame(frameId)
      window.removeEventListener('scroll', scheduleParallax)
      window.removeEventListener('resize', scheduleParallax)
      motionPreference.removeEventListener('change', scheduleParallax)
      mutationObserver.disconnect()
      revealObserver.disconnect()
      root.classList.remove('has-scroll-effects')
      root.querySelectorAll(parallaxSelector).forEach((element) => {
        element.style.removeProperty('--scroll-shift')
      })
    }
  }, [rootRef])
}
