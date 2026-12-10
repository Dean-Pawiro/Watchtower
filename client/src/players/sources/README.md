# Player sources

This folder holds one file per embedded player source, plus `order.js`. Only this
README is in git: the source files stay on the development PC (keep a copy somewhere
safe, they are not on GitHub).

Each source file exports one adapter that follows the contract in `../types.js`
(id, name, supports, getSource, listen, ...). `../index.js` picks up every adapter
in this folder by itself.

`order.js` sets the order Auto tries them in, per media type:

```js
export const order = {
  movie: ['source-a', 'source-b'],
  tv: ['source-a', 'source-b'],
  anime: ['source-c', 'source-a'],
};
```

Without `order.js`, Auto tries every source in file-name order. With no sources at
all, the app offers only "Where to watch".

Check `e.origin` on every postMessage from a player iframe.
