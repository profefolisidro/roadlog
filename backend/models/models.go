package models

import (
	"strconv"
	"strings"
	"time"
)

type User struct {
	ID        uint      `json:"id" gorm:"primaryKey"`
	Name      string    `json:"name"`
	Email     string    `json:"email" gorm:"uniqueIndex"`
	Password  string    `json:"-"`
	// PasskeyHandle is the random WebAuthn user handle stored inside this user's passkeys.
	PasskeyHandle string    `json:"-" gorm:"index"`
	CreatedAt     time.Time `json:"createdAt"`
}

// Attachment is a receipt photo or PDF of a fill-up or expense; the file is DATA_DIR/attachments/<ID>.
type Attachment struct {
	ID        uint      `json:"id" gorm:"primaryKey"`
	OwnerType string    `json:"ownerType" gorm:"index:idx_att_owner"`
	OwnerID   uint      `json:"ownerId" gorm:"index:idx_att_owner"`
	Filename  string    `json:"filename"`
	Mime      string    `json:"mime"`
	Size      int64     `json:"size"`
	CreatedAt time.Time `json:"createdAt"`
}

// Passkey is one WebAuthn credential of a user. Data holds the full webauthn.Credential as JSON.
type Passkey struct {
	ID           uint       `json:"id" gorm:"primaryKey"`
	UserID       uint       `json:"-" gorm:"index"`
	Name         string     `json:"name"`
	CredentialID string     `json:"-" gorm:"uniqueIndex"`
	Data         string     `json:"-"`
	CreatedAt    time.Time  `json:"createdAt"`
	LastUsedAt   *time.Time `json:"lastUsedAt"`
}

type Vehicle struct {
	ID          uint      `json:"id" gorm:"primaryKey"`
	Name        string    `json:"name"`
	Make        string    `json:"make"`
	Model       string    `json:"model"`
	Year        int       `json:"year"`
	Plate       string    `json:"plate"`
	FuelType    string    `json:"fuelType"`
	Color       string    `json:"color"`
	Active      *bool     `json:"active" gorm:"default:true"`
	ShowInStats *bool     `json:"showInStats" gorm:"default:true"`
	UserID      uint      `json:"userId"`
	CreatedAt   time.Time `json:"createdAt"`
}

type Fillup struct {
	ID             uint      `json:"id" gorm:"primaryKey"`
	VehicleID      uint      `json:"vehicleId"`
	Date           time.Time `json:"date"`
	Odometer       float64   `json:"odometer"`
	FuelAmount     float64   `json:"fuelAmount"`
	PricePerUnit   float64   `json:"pricePerUnit"`
	TotalCost      float64   `json:"totalCost"`
	FullTank       bool      `json:"fullTank"`
	MissedPrevious bool      `json:"missedPrevious"`
	Station        string    `json:"station"`
	Notes          string    `json:"notes"`
	CreatedAt      time.Time `json:"createdAt"`
}

type Expense struct {
	ID               uint       `json:"id" gorm:"primaryKey"`
	VehicleID        uint       `json:"vehicleId"`
	Date             time.Time  `json:"date"`
	Amount           float64    `json:"amount"`
	Category         string     `json:"category"`
	Notes            string     `json:"notes"`
	// Odometer is informational only (e.g. "oil changed at 84 200 km"); no distance or consumption
	// figure is calculated from it. It is the starting point of a km-based service reminder.
	Odometer         *float64   `json:"odometer"`
	Recurring        bool       `json:"recurring"`
	Interval         string     `json:"interval"`
	NextDue          *time.Time `json:"nextDue"`
	NotifyDaysBefore int        `json:"notifyDaysBefore" gorm:"default:7"`
	RecurringActive  *bool      `json:"recurringActive" gorm:"default:true"`
	NotifiedAt       *time.Time `json:"notifiedAt"`
	CreatedAt        time.Time  `json:"createdAt"`
}

// IsPayment reports whether the expense is money actually spent. A recurring expense that was
// entered as "already paid" is both the payment (Date) and the template for the next one
// (NextDue after Date); one entered for the future only is a template (NextDue == Date).
func (e Expense) IsPayment() bool {
	return !e.Recurring || e.NextDue == nil || !e.NextDue.Equal(e.Date)
}

type UserPreference struct {
	ID    uint   `json:"id" gorm:"primaryKey"`
	Key   string `json:"key" gorm:"uniqueIndex"`
	Value string `json:"value"`
}

type Station struct {
	ID       uint   `json:"id" gorm:"primaryKey"`
	Name     string `json:"name"`
	FuelType string `json:"fuelType"`
}

type FillupPrefill struct {
	Odometer      *float64           `json:"odometer"`
	PricePerUnit  *float64           `json:"pricePerUnit"`
	Station       *string            `json:"station"`
	FullTank      *bool              `json:"fullTank"`
	StationPrices map[string]float64 `json:"stationPrices"`
}

type VehicleEVCC struct {
	ID                  uint      `json:"id" gorm:"primaryKey"`
	VehicleID           uint      `json:"vehicleId"`
	URL                 string    `json:"url"`
	EVCCVehicle         string    `json:"evccVehicle"`
	EVCCLoadpoint       string    `json:"evccLoadpoint"`
	Label               string    `json:"label"`
	SyncSince           string    `json:"syncSince"`
	LastSyncedSessionID int       `json:"lastSyncedSessionId"`
	AutoSync            bool      `json:"autoSync"`
	SyncTime            string    `json:"syncTime"`
	FallbackPrice       float64   `json:"fallbackPrice"`
	CreatedAt           time.Time `json:"createdAt"`
}

type VehicleStats struct {
	TotalFillups   int64   `json:"totalFillups"`
	TotalSpent     float64 `json:"totalSpent"`
	AvgConsumption float64 `json:"avgConsumption"`
	TotalDistance  float64 `json:"totalDistance"`
}

type Reminder struct {
	ID               uint       `json:"id" gorm:"primaryKey"`
	VehicleID        uint       `json:"vehicleId"`
	Title            string     `json:"title"`
	DueDate          *time.Time `json:"dueDate"`
	DueOdometer      *float64   `json:"dueOdometer"`
	// ExpenseID links a service reminder to the expense (service visit) it was created from.
	ExpenseID        *uint      `json:"expenseId" gorm:"index"`
	// NotifyKmBefore: how many km before DueOdometer it counts as due soon (default 1000).
	NotifyKmBefore   float64    `json:"notifyKmBefore"`
	RepeatMonths     int        `json:"repeatMonths"`
	RepeatKm         float64    `json:"repeatKm"`
	NotifyDaysBefore int        `json:"notifyDaysBefore" gorm:"default:7"`
	Notes            string     `json:"notes"`
	Done             bool       `json:"done"`
	DoneDate         *time.Time `json:"doneDate"`
	NotifiedAt       *time.Time `json:"notifiedAt"`
	CreatedAt        time.Time  `json:"createdAt"`
}

type NotificationConfig struct {
	ID      uint   `json:"id" gorm:"primaryKey"`
	Type    string `json:"type"`
	Enabled bool   `json:"enabled"`
	Config  string `json:"config"`
}

type AuditEntry struct {
	ID         uint      `json:"id" gorm:"primaryKey"`
	UserID     uint      `json:"userId"`
	Action     string    `json:"action"`
	EntityType string    `json:"entityType"`
	EntityID   uint      `json:"entityId"`
	Details    string    `json:"details"`
	IP         string    `json:"ip"`
	CreatedAt  time.Time `json:"createdAt"`
}

type BackupConfig struct {
	ID         uint       `json:"id" gorm:"primaryKey"`
	Enabled    bool       `json:"enabled"`
	Type       string     `json:"type"`       // "webdav" or "local"
	Schedule   string     `json:"schedule"`   // "daily", "weekly", or "monthly"
	Time       string     `json:"time"`       // HH:MM (24h format)
	Weekday    int        `json:"weekday"`    // 0=Sunday, 1=Monday, ..., 6=Saturday (for weekly)
	DayOfMonth int        `json:"dayOfMonth"` // 1-28 (for monthly)
	Retain     int        `json:"retain"`     // number of backups to keep
	URL        string     `json:"url"`        // WebDAV URL
	Username   string     `json:"username"`
	Password   string     `json:"password"`
	Path       string     `json:"path"`       // local path
	LastRun    *time.Time `json:"lastRun"`
	LastStatus string     `json:"lastStatus"` // "ok" or error message
}

// IntervalMonths returns how many months a recurring expense interval spans: the named intervals
// (monthly, quarterly, halfyearly, yearly, biennial) or a custom "months:N" (1–120). 0 = unknown.
func IntervalMonths(interval string) int {
	switch interval {
	case "monthly":
		return 1
	case "quarterly":
		return 3
	case "halfyearly":
		return 6
	case "yearly":
		return 12
	case "biennial":
		return 24
	}
	if strings.HasPrefix(interval, "months:") {
		if n, err := strconv.Atoi(strings.TrimPrefix(interval, "months:")); err == nil && n >= 1 && n <= 120 {
			return n
		}
	}
	return 0
}
