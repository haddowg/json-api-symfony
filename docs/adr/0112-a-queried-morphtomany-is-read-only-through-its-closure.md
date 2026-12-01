# A queried MorphToMany is read only through its closure

A `MorphToMany` declared with `queriedBy()` is routed through every identified-relation path, but each one that reads a page hands core's `LinkRowQuery` to the closure instead of narrowing it and querying link rows, and the include batcher reads nothing for it. A parent's document needs no linkage, and a provider can't query rows it was never told about, so neither the Doctrine nor the in-memory provider takes part and both kernels serve the relation identically.
