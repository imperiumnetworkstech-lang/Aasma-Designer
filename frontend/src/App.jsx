import { lazy, Suspense } from 'react';
import { Route, Routes, Link, useParams } from 'react-router-dom';
import Layout from './components/Layout.jsx';
import { Spinner } from './components/Common.jsx';
import Home from './pages/Home.jsx';
import Listing from './pages/Listing.jsx';
import Product from './pages/Product.jsx';
import Bag from './pages/Bag.jsx';
import Checkout from './pages/Checkout.jsx';
import Login from './pages/Login.jsx';
import Track from './pages/Track.jsx';
import { OrderDetail, OrderList, OrderSuccess } from './pages/Orders.jsx';
import { Account, StaticPage, Wishlist } from './pages/Account.jsx';

const Admin = lazy(() => import('./admin/AdminApp.jsx'));
const Page = () => <StaticPage slug={useParams().slug} />;

export default function App() {
  return (
    <Suspense fallback={<Spinner />}>
      <Routes>
        <Route path="/admin/*" element={<Admin />} />
        <Route element={<Layout />}>
          <Route index element={<Home />} />
          <Route path="shop/:slug" element={<Listing />} />
          <Route path="search" element={<Listing search />} />
          <Route path="p/:slug" element={<Product />} />
          <Route path="login" element={<Login />} />
          <Route path="bag" element={<Bag />} />
          <Route path="checkout" element={<Checkout />} />
          <Route path="track" element={<Track />} />
          <Route path="orders" element={<OrderList />} />
          <Route path="orders/:no" element={<OrderDetail />} />
          <Route path="order-success/:no" element={<OrderSuccess />} />
          <Route path="wishlist" element={<Wishlist />} />
          <Route path="account" element={<Account />} />
          <Route path="page/:slug" element={<Page />} />
          <Route path="*" element={<div className="empty container"><h3>Page not found</h3><Link to="/" className="btn pink" style={{ display: 'inline-flex' }}>Go home</Link></div>} />
        </Route>
      </Routes>
    </Suspense>
  );
}
