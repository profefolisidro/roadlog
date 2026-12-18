package models

import (
	"testing"
	"time"
)

func TestIsPayment(t *testing.T) {
	paid := time.Date(2025, 11, 21, 12, 33, 0, 0, time.UTC)
	next := paid.AddDate(1, 0, 0)
	cases := []struct {
		name string
		e    Expense
		want bool
	}{
		{"plain expense", Expense{Date: paid}, true},
		{"recurring, already paid", Expense{Date: paid, Recurring: true, NextDue: &next}, true},
		{"recurring, future template", Expense{Date: next, Recurring: true, NextDue: &next}, false},
		{"recurring without next due", Expense{Date: paid, Recurring: true}, true},
	}
	for _, c := range cases {
		if got := c.e.IsPayment(); got != c.want {
			t.Errorf("%s: IsPayment() = %v, want %v", c.name, got, c.want)
		}
	}
}

func TestIntervalMonths(t *testing.T) {
	cases := map[string]int{"monthly": 1, "quarterly": 3, "halfyearly": 6, "yearly": 12, "biennial": 24, "months:18": 18, "months:0": 0, "months:121": 0, "months:x": 0, "": 0, "weekly": 0}
	for in, want := range cases {
		if got := IntervalMonths(in); got != want {
			t.Errorf("IntervalMonths(%q) = %d, want %d", in, got, want)
		}
	}
}
