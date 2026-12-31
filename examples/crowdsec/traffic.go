// Local-only synthetic IP workload for the disposable Nginx lab.
package main

import (
	"bufio"
	"encoding/json"
	"fmt"
	"io"
	"math/rand"
	"net/http"
	"os"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
)

type Sample struct {
	Requests, Errors, Missed int64
	P50, P95, P99, Max       int64
	Rate                     float64
}

func number(i int) int {
	n, err := strconv.Atoi(os.Args[i])
	if err != nil || n < 0 {
		panic("invalid test parameter")
	}
	return n
}

func main() {
	scheduled := len(os.Args) == 9 && os.Args[8] == "scheduled"
	port, mode, path := number(1), os.Args[2], os.Args[3]
	warmup, seconds, seed, rate := number(4), number(5), number(6), number(7)
	if seconds < 1 || port < 1024 || port > 65535 || (path != "sample" && path != "plain") {
		panic("expected lab endpoint")
	}
	var denied, allowed []string
	file, err := os.Open("traffic.txt")
	if err != nil {
		panic(err)
	}
	scan := bufio.NewScanner(file)
	for scan.Scan() {
		fields := strings.Fields(scan.Text())
		allowed = append(allowed, fields[0])
		if len(fields) == 2 {
			denied = append(denied, fields[1])
		}
	}
	if scan.Err() != nil || len(allowed) == 0 || (mode != "allow" && len(denied) == 0) {
		panic("invalid fixture")
	}
	file.Close()
	base := fmt.Sprintf("http://127.0.0.1:%d/", port)
	const concurrency = 32
	client := &http.Client{
		Transport:     &http.Transport{MaxIdleConnsPerHost: concurrency},
		Timeout:       3 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	var wg sync.WaitGroup
	var lock sync.Mutex
	var total Sample
	hist := make([]int64, 100001)
	// Retain the tail instead of clipping long queues at 100 milliseconds.
	var overflow []int64
	begin := time.Now().Add(time.Duration(warmup) * time.Second)
	end := begin.Add(time.Duration(seconds) * time.Second)
	fmt.Println("ready")
	for j := 0; j < concurrency; j++ {
		wg.Add(1)
		go func(id int) {
			defer wg.Done()
			rng := rand.New(rand.NewSource(int64(seed*concurrency + id)))
			local := make([]int64, len(hist))
			var timings []int64
			var result Sample
			start := begin.Add(-time.Duration(warmup) * time.Second)
			for i := id; ; i += concurrency {
				var next time.Time
				if rate > 0 {
					next = start.Add(time.Duration(i) * time.Second / time.Duration(rate))
					if !next.Before(end) {
						break
					}
					if time.Since(next) > time.Second {
						result.Missed++
						continue
					}
					time.Sleep(time.Until(next))
				}
				blocked := mode == "block" || mode == "mixed" && rng.Intn(2) == 1 ||
					mode == "mostly-allowed" && rng.Intn(100) == 0
				pool, code, route := allowed, 200, path
				if blocked {
					pool, code = denied, 403
					if path == "plain" {
						route = "plain-deny"
					}
				}
				req, _ := http.NewRequest("GET", base+route, nil)
				req.Header.Set("X-Lab-Ip", pool[rng.Intn(len(pool))])
				t := time.Now()
				// Fixed-rate comparisons include any generator queuing delay
				// and account for every scheduled request, even a late one.
				if scheduled && rate > 0 {
					t = next
				}
				if !t.Before(end) {
					break
				}
				res, err := client.Do(req)
				if err == nil {
					_, err = io.Copy(io.Discard, res.Body)
					res.Body.Close()
				}
				if err != nil || res.StatusCode != code {
					result.Errors++
				}
				if t.Before(begin) {
					continue
				}
				elapsed := time.Since(t).Microseconds()
				if elapsed < int64(len(local)) {
					local[elapsed]++
				} else {
					timings = append(timings, elapsed)
				}
				result.Max = max(result.Max, elapsed)
				result.Requests++
			}
			lock.Lock()
			overflow = append(overflow, timings...)
			total.Requests += result.Requests
			total.Errors += result.Errors
			total.Missed += result.Missed
			total.Max = max(total.Max, result.Max)
			for i, n := range local {
				hist[i] += n
			}
			lock.Unlock()
		}(j)
	}
	wg.Wait()
	slices.Sort(overflow)
	quantile := func(percent int64) int64 {
		if total.Requests == 0 {
			return 0
		}
		rank := (total.Requests*percent + 99) / 100
		for i, count := range hist {
			if rank <= count {
				return int64(i)
			}
			rank -= count
		}
		return overflow[rank-1]
	}
	total.P50, total.P95, total.P99 = quantile(50), quantile(95), quantile(99)
	total.Rate = float64(total.Requests) / float64(seconds)
	json.NewEncoder(os.Stdout).Encode(total)
}
