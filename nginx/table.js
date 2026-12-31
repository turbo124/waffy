// A dense reverse index (@1, @2, ...) supports bounded exports and cleanup.
// Each network stores "expiry:index". The reverse index is also a min-heap:
// expiring keys precede permanent keys, so expiry needs no dictionary scan.
function expiry(value) {
    return value === undefined ? -1 : parseInt(value, 10);
}

function rank(deadline) {
    return deadline || Infinity;
}

function prefixes(state, key) {
    return key.indexOf('/') === 8 ? state.v4 : state.v6;
}

class Table {
    constructor(data, state, journal = null) {
        this.data = data;
        this.state = state;
        this.journal = journal;
    }

    set(key, value) {
        if (this.journal && !this.journal.has(key)) {
            this.journal.set(key, this.data.get(key));
        }
        if (value === undefined) {
            this.data.delete(key);
        } else {
            this.data.set(key, value);
        }
    }

    move(key, deadline, index) {
        this.set('@' + index, key);
        this.set(key, deadline + ':' + index);
    }

    // Sift a new or moved entry towards the root or down through its children.
    place(key, deadline, index) {
        const priority = rank(deadline);
        while (index > 1 && deadline) {
            const parent = index >> 1;
            const other = this.data.get('@' + parent);
            const when = expiry(this.data.get(other));
            if (rank(when) <= priority) break;
            this.move(other, when, index);
            index = parent;
        }
        while (2 * index <= this.state.count) {
            let child = 2 * index;
            let other = this.data.get('@' + child);
            let when = expiry(this.data.get(other));
            if (child < this.state.count) {
                const right = this.data.get('@' + (child + 1));
                const rightTime = expiry(this.data.get(right));
                if (rank(rightTime) < rank(when)) {
                    child++;
                    other = right;
                    when = rightTime;
                }
            }
            if (rank(when) >= priority) break;
            this.move(other, when, index);
            index = child;
        }
        this.move(key, deadline, index);
    }

    change(key, deadline) {
        const old = this.data.get(key);
        const previous = expiry(old);
        if (previous === deadline) return;

        const counts = prefixes(this.state, key);
        const bits = key.slice(key.indexOf('/') + 1);
        if (old === undefined) {
            counts[bits] = (counts[bits] || 0) + 1;
            this.place(key, deadline, ++this.state.count);
            return;
        }

        const index = Number(old.slice(old.indexOf(':') + 1));
        if (deadline >= 0) {
            this.place(key, deadline, index);
            return;
        }

        if (--counts[bits] === 0) delete counts[bits];
        const last = this.state.count--;
        this.set(key, undefined);
        if (last !== index) {
            const tail = this.data.get('@' + last);
            this.place(tail, expiry(this.data.get(tail)), index);
        }
        this.set('@' + last, undefined);
    }

    due(now) {
        if (this.state.count === 0) return false;
        const first = this.data.get('@1');
        return rank(expiry(this.data.get(first))) <= now;
    }
}

export default {Table, expiry};
