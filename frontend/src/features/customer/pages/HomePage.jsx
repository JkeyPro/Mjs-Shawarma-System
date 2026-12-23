import { useEffect, useState } from "react";
import { ArrowRight } from "lucide-react";
import { api } from "../../../api/client.js";
import usePointerTilt from "../../../hooks/usePointerTilt.js";
import ProductCard from "../components/ProductCard.jsx";

export default function HomePage({ onNavigate }) {
  const [products, setProducts] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [retryKey, setRetryKey] = useState(0);
  const heroTiltHandlers = usePointerTilt(3);

  useEffect(() => {
    let active = true;
    api
      .get("/products", { params: { per_page: 6 } })
      .then(({ data }) => {
        if (active) setProducts(data.products.data);
      })
      .catch((requestError) => {
        if (active)
          setError(
            requestError.response?.data?.message ??
              "The menu could not be loaded.",
          );
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [retryKey]);

  const retryProducts = () => {
    setError("");
    setLoading(true);
    setRetryKey((current) => current + 1);
  };

  return (
    <main className="page storefront-home">
      <section className="home-hero" aria-label="Welcome to MJ's Shawarma">
        <div className="hero-copy">
          <div className="hero-kicker">
            <span className="hero-kicker-mark" aria-hidden="true" />
            <span className="eyebrow">Fresh off the grill</span>
          </div>
          <h1>
            Welcome!.
            <br />
            <span>My New Changes.</span>
          </h1>
          <p>Juicy shawarma, golden fries and a whole lot of flavor.</p>
          <div className="hero-actions">
            <button
              className="button"
              type="button"
              onClick={() => onNavigate("menu")}
            >
              Explore the menu{" "}
              <ArrowRight aria-hidden="true" size={17} strokeWidth={1.9} />
            </button>
            <span className="hero-note">Always best. Freshly made.</span>
          </div>
        </div>
        <div
          className="hero-photo"
          data-scroll-parallax="14"
          role="img"
          aria-label="Fresh shawarma wrap"
          {...heroTiltHandlers}
        >
          <span
            className="hero-food hero-food--pepper"
            data-scroll-parallax="24"
            aria-hidden="true"
          />
          <span
            className="hero-food hero-food--tomato"
            data-scroll-parallax="18"
            aria-hidden="true"
          />
          <span className="hero-photo-caption">MJ's Shawarma</span>
        </div>
      </section>
      <div className="section-head home-section-head" data-scroll-reveal>
        <div>
          <span className="eyebrow">Made for your appetite</span>
          <h2>Our menu</h2>
          <span className="small-text muted">
            Browse freshly prepared favorites.
          </span>
        </div>
        <button
          className="button ghost small"
          type="button"
          onClick={() => onNavigate("menu")}
        >
          View all <ArrowRight aria-hidden="true" size={16} strokeWidth={1.9} />
        </button>
      </div>
      {error && (
        <div className="storefront-error" role="alert">
          <p>{error}</p>
          <button className="text-button" onClick={retryProducts} type="button">
            Try again
          </button>
        </div>
      )}
      {loading ? (
        <section
          className="product-grid home-product-grid"
          aria-label="Loading featured products"
          aria-busy="true"
        >
          <span className="sr-only" role="status">
            Loading featured products…
          </span>
          {Array.from({ length: 6 }, (_, index) => (
            <div className="skeleton-card" key={index}>
              <span className="loading-skeleton skeleton-photo" />
              <span className="loading-skeleton skeleton-line" />
              <span className="loading-skeleton skeleton-line short" />
              <span className="loading-skeleton skeleton-button" />
            </div>
          ))}
        </section>
      ) : products.length ? (
        <section className="product-grid home-product-grid">
          {products.map((product) => (
            <ProductCard
              key={product.id}
              loginReturnTo="/"
              product={product}
              onNavigate={onNavigate}
            />
          ))}
        </section>
      ) : (
        !error && (
          <section className="panel panel-pad home-empty">
            <h3>The menu is being prepared.</h3>
            <p className="muted">Please check back soon.</p>
          </section>
        )
      )}
    </main>
  );
}
