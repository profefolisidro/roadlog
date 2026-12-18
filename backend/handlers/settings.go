package handlers

import (
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
	"roadlog/db"
	"roadlog/models"

	"github.com/gin-gonic/gin"
)

type SettingsResponse struct {
	PrefillPrice          bool   `json:"prefillPrice"`
	PrefillStation        bool   `json:"prefillStation"`
	PrefillOdometer       bool   `json:"prefillOdometer"`
	PrefillPricePerStation bool  `json:"prefillPricePerStation"`
	Currency              string `json:"currency"`
	VolumeUnit            string `json:"volumeUnit"`
	DistanceUnit          string `json:"distanceUnit"`
	DateFormat            string `json:"dateFormat"`
	Timezone              string `json:"timezone"`
}

func GetSettings(c *gin.Context) {
	s := SettingsResponse{PrefillPrice: true, PrefillStation: true, PrefillOdometer: true, PrefillPricePerStation: true, Currency: "EUR", VolumeUnit: "L", DistanceUnit: "km", DateFormat: "DD/MM/YYYY"}
	var prefs []models.UserPreference
	db.DB.Where("`key` IN ?", []string{"prefill_price", "prefill_station", "prefill_odometer", "prefill_price_per_station", "currency", "volume_unit", "distance_unit", "date_format", "timezone"}).Find(&prefs)
	for _, p := range prefs {
		switch p.Key {
		case "prefill_price":
			if p.Value == "false" { s.PrefillPrice = false }
		case "prefill_station":
			if p.Value == "false" { s.PrefillStation = false }
		case "prefill_odometer":
			if p.Value == "false" { s.PrefillOdometer = false }
		case "prefill_price_per_station":
			if p.Value == "false" { s.PrefillPricePerStation = false }
		case "currency":
			if p.Value != "" { s.Currency = p.Value }
		case "volume_unit":
			if p.Value != "" { s.VolumeUnit = p.Value }
		case "distance_unit":
			if p.Value != "" { s.DistanceUnit = p.Value }
		case "date_format":
			if p.Value != "" { s.DateFormat = p.Value }
		case "timezone":
			if p.Value != "" { s.Timezone = p.Value }
		}
	}
	c.JSON(http.StatusOK, s)
}

func UpdateSettings(c *gin.Context) {
	var input SettingsResponse
	if err := c.ShouldBindJSON(&input); err != nil {
		c.JSON(http.StatusBadRequest, gin.H{"error": err.Error()})
		return
	}
	upsert := func(key string, val string) {
		db.DB.Where(models.UserPreference{Key: key}).Assign(models.UserPreference{Value: val}).FirstOrCreate(&models.UserPreference{})
	}
	boolStr := func(b bool) string { if b { return "true" }; return "false" }
	upsert("prefill_price", boolStr(input.PrefillPrice))
	upsert("prefill_station", boolStr(input.PrefillStation))
	upsert("prefill_odometer", boolStr(input.PrefillOdometer))
	upsert("prefill_price_per_station", boolStr(input.PrefillPricePerStation))
	upsert("currency", input.Currency)
	upsert("volume_unit", input.VolumeUnit)
	upsert("distance_unit", input.DistanceUnit)
	upsert("date_format", input.DateFormat)
	upsert("timezone", input.Timezone)
	c.JSON(http.StatusOK, input)
}

// Dashboard layout (which cards, their order, size and settings) is kept per user as JSON.
func dashLayoutKey(c *gin.Context) string {
	uid, _ := c.Get("userID")
	return fmt.Sprintf("dashboard_layout_%v", uid)
}

func GetDashboardLayout(c *gin.Context) {
	var p models.UserPreference
	if db.DB.Where("`key` = ?", dashLayoutKey(c)).First(&p).Error != nil {
		c.JSON(http.StatusOK, gin.H{"layout": nil})
		return
	}
	c.JSON(http.StatusOK, gin.H{"layout": p.Value})
}

func PutDashboardLayout(c *gin.Context) {
	var in struct {
		Layout string `json:"layout"`
	}
	if err := c.ShouldBindJSON(&in); err != nil || len(in.Layout) > 64*1024 || !json.Valid([]byte(in.Layout)) {
		c.JSON(http.StatusBadRequest, gin.H{"error": "invalid layout"})
		return
	}
	key := dashLayoutKey(c)
	db.DB.Where(models.UserPreference{Key: key}).Assign(models.UserPreference{Value: in.Layout}).FirstOrCreate(&models.UserPreference{})
	c.JSON(http.StatusOK, gin.H{"ok": true})
}

// Expense categories are shared by everyone (like the other settings). Stored as a JSON array of
// names; the built-in list is used until someone edits it. Expenses keep the category as plain
// text, so renaming or removing one here never changes existing entries.
var DefaultExpenseCategories = []string{"Insurance", "Service", "Repair", "Tires", "Car Wash", "Parking", "Tolls", "Tax", "Purchase", "Sale", "Other"}

func GetExpenseCategories(c *gin.Context) {
	var p models.UserPreference
	list := DefaultExpenseCategories
	if db.DB.Where("`key` = ?", "expense_categories").First(&p).Error == nil {
		var saved []string
		if json.Unmarshal([]byte(p.Value), &saved) == nil && len(saved) > 0 {
			list = saved
		}
	}
	c.JSON(http.StatusOK, gin.H{"categories": list, "defaults": DefaultExpenseCategories})
}

func PutExpenseCategories(c *gin.Context) {
	var in struct {
		Categories []string `json:"categories"`
	}
	if err := c.ShouldBindJSON(&in); err != nil {
		c.JSON(http.StatusBadRequest, gin.H{"error": "invalid categories"})
		return
	}
	seen := map[string]bool{}
	out := []string{}
	for _, s := range in.Categories {
		s = strings.TrimSpace(s)
		if s == "" || len(s) > 40 || seen[strings.ToLower(s)] {
			continue
		}
		seen[strings.ToLower(s)] = true
		out = append(out, s)
	}
	if len(out) == 0 || len(out) > 100 {
		c.JSON(http.StatusBadRequest, gin.H{"error": "need 1 to 100 categories"})
		return
	}
	b, _ := json.Marshal(out)
	db.DB.Where(models.UserPreference{Key: "expense_categories"}).Assign(models.UserPreference{Value: string(b)}).FirstOrCreate(&models.UserPreference{})
	c.JSON(http.StatusOK, gin.H{"categories": out})
}

// UI language is per user (parents can use German while you use English). Empty = follow the browser.
var SupportedLanguages = map[string]bool{"en": true, "de": true, "sk": true, "cs": true, "pl": true}

func langKey(c *gin.Context) string {
	uid, _ := c.Get("userID")
	return fmt.Sprintf("language_%v", uid)
}

func GetLanguage(c *gin.Context) {
	var p models.UserPreference
	lang := ""
	if db.DB.Where("`key` = ?", langKey(c)).First(&p).Error == nil && SupportedLanguages[p.Value] {
		lang = p.Value
	}
	c.JSON(http.StatusOK, gin.H{"language": lang})
}

func PutLanguage(c *gin.Context) {
	var in struct {
		Language string `json:"language"`
	}
	if err := c.ShouldBindJSON(&in); err != nil || (in.Language != "" && !SupportedLanguages[in.Language]) {
		c.JSON(http.StatusBadRequest, gin.H{"error": "unsupported language"})
		return
	}
	db.DB.Where(models.UserPreference{Key: langKey(c)}).Assign(models.UserPreference{Value: in.Language}).FirstOrCreate(&models.UserPreference{})
	c.JSON(http.StatusOK, gin.H{"language": in.Language})
}
