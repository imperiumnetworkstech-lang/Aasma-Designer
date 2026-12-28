import React from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import App from './App.jsx';
import { AppProvider } from './store.jsx';
import './styles.css';

class Boundary extends React.Component {
  state = { e: false };
  static getDerivedStateFromError() { return { e: true }; }
  render() { return this.state.e ? <div style={{ padding: 60, textAlign: 'center' }}><h2>Something went wrong</h2><p><a href="/">Reload AASMA</a></p></div> : this.props.children; }
}

createRoot(document.getElementById('root')).render(
  <Boundary><BrowserRouter><AppProvider><App /></AppProvider></BrowserRouter></Boundary>
);
