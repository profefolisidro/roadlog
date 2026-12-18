package main

import (
	"embed"
	"net/http"
	"os"
	"strings"
	"roadlog/db"
	"roadlog/handlers"

	"github.com/gin-contrib/cors"
	"github.com/gin-gonic/gin"
)

var Version = "dev"

//go:embed static/index.html
var staticFS embed.FS

//go:embed static/favicon.png
var faviconData []byte

// PWA: manifest, service worker and app icons.
//
//go:embed static/manifest.webmanifest static/sw.js static/icon-192.png static/icon-512.png static/apple-touch-icon.png
var pwaFS embed.FS

// UI translations: static/lang/<code>.json, English text -> translated text (English is built in)
//
//go:embed static/lang/*.json
var langFS embed.FS

func main() {
	if os.Getenv("DATA_DIR") == "" {
		os.Setenv("DATA_DIR", ".")
	}
	db.Init()
	handlers.InitAuth()
	handlers.RunEVCCScheduler()
	handlers.RunReminderScheduler()
	handlers.RunBackupScheduler()

	r := gin.Default()
	r.Use(cors.Default())

	api := r.Group("/api")
	{
		api.POST("/register", handlers.RateLimitMiddleware(), handlers.Register)
		api.POST("/login", handlers.RateLimitMiddleware(), handlers.Login)
		api.GET("/auth/config", handlers.AuthConfig)
		api.POST("/passkeys/login/begin", handlers.PasskeyLoginBegin)
		api.POST("/passkeys/login/finish", handlers.RateLimitMiddleware(), handlers.PasskeyLoginFinish)
		api.GET("/version", func(c *gin.Context) {
			c.JSON(http.StatusOK, gin.H{"version": Version})
		})
	}

	auth := api.Group("/", handlers.AuthMiddleware())
	{
		auth.GET("/dashboard", handlers.GetDashboard)
		auth.GET("/dashboard/layout", handlers.GetDashboardLayout)
		auth.PUT("/dashboard/layout", handlers.PutDashboardLayout)
		auth.GET("/settings", handlers.GetSettings)
		auth.PUT("/settings", handlers.UpdateSettings)
		auth.GET("/settings/categories", handlers.GetExpenseCategories)
		auth.PUT("/settings/categories", handlers.PutExpenseCategories)
		auth.GET("/me/language", handlers.GetLanguage)
		auth.PUT("/me/language", handlers.PutLanguage)

		auth.GET("/users", handlers.ListUsers)
		auth.POST("/users", handlers.CreateUser)
		auth.PUT("/users/password", handlers.ChangePassword)
		auth.GET("/attachments", handlers.ListAttachments)
		auth.GET("/attachments/counts", handlers.AttachmentCounts)
		auth.POST("/attachments", handlers.UploadAttachment)
		auth.GET("/attachments/:id/file", handlers.GetAttachmentFile)
		auth.DELETE("/attachments/:id", handlers.DeleteAttachment)
		auth.GET("/passkeys", handlers.ListPasskeys)
		auth.POST("/passkeys/register/begin", handlers.PasskeyRegisterBegin)
		auth.POST("/passkeys/register/finish", handlers.PasskeyRegisterFinish)
		auth.PUT("/passkeys/:id", handlers.RenamePasskey)
		auth.DELETE("/passkeys/:id", handlers.DeletePasskey)
		auth.DELETE("/users/:id", handlers.DeleteUser)

		auth.GET("/backup", handlers.Backup)
		auth.POST("/restore", handlers.Restore)

		auth.GET("/vehicles", handlers.GetVehicles)
		auth.POST("/vehicles", handlers.CreateVehicle)
		auth.GET("/vehicles/:id", handlers.GetVehicle)
		auth.PUT("/vehicles/:id", handlers.UpdateVehicle)
		auth.DELETE("/vehicles/:id", handlers.DeleteVehicle)
		auth.GET("/vehicles/:id/export", handlers.ExportVehicleCSV)

		auth.GET("/vehicles/:id/fillups", handlers.GetFillups)
		auth.POST("/vehicles/:id/fillups", handlers.CreateFillup)
		auth.PUT("/fillups/:id", handlers.UpdateFillup)
		auth.DELETE("/fillups/:id", handlers.DeleteFillup)

		auth.GET("/vehicles/:id/expenses", handlers.GetExpenses)
		auth.POST("/vehicles/:id/expenses", handlers.CreateExpense)
		auth.PUT("/expenses/:id", handlers.UpdateExpense)
		auth.DELETE("/expenses/:id", handlers.DeleteExpense)
		auth.GET("/vehicles/:id/expenses/export", handlers.ExportExpenseCSV)

		auth.POST("/fillups/bulk-delete", handlers.BulkDeleteFillups)
		auth.POST("/expenses/bulk-delete", handlers.BulkDeleteExpenses)

		auth.GET("/vehicles/:id/fillups/prefill", handlers.GetFillupPrefill)
		auth.GET("/vehicles/:id/stats", handlers.GetVehicleStats)
		auth.GET("/vehicles/:id/chart", handlers.GetVehicleChartData)
		auth.GET("/vehicles/:id/ev-stats", handlers.GetEVStats)

		auth.GET("/stations", handlers.GetStations)
		auth.POST("/stations", handlers.CreateStation)
		auth.DELETE("/stations/:id", handlers.DeleteStation)

		auth.POST("/import/parse", handlers.ParseCSVHeaders)
		auth.POST("/import", handlers.ImportCSV)
		auth.POST("/import/expenses", handlers.ImportExpenses)

		auth.GET("/evcc/discover", handlers.EVCCDiscover)
		auth.GET("/vehicles/:id/evcc", handlers.GetVehicleEVCCSources)
		auth.POST("/vehicles/:id/evcc", handlers.CreateVehicleEVCCSource)
		auth.DELETE("/evcc/:id", handlers.DeleteVehicleEVCCSource)
		auth.PUT("/evcc/:id", handlers.UpdateVehicleEVCCSource)
		auth.POST("/vehicles/:id/evcc/sync", handlers.SyncVehicleEVCC)

		auth.POST("/expenses/:id/confirm", handlers.ConfirmRecurringExpense)
		auth.POST("/expenses/:id/end", handlers.EndRecurringExpense)

		auth.GET("/due-soon", handlers.GetDueSoon)
		auth.GET("/history", handlers.GetHistory)

		auth.GET("/vehicles/:id/reminders", handlers.GetReminders)
		auth.POST("/vehicles/:id/reminders", handlers.CreateReminder)
		auth.PUT("/reminders/:id", handlers.UpdateReminder)
		auth.DELETE("/reminders/:id", handlers.DeleteReminder)
		auth.POST("/reminders/:id/done", handlers.MarkReminderDone)

		auth.GET("/notifications", handlers.GetNotifications)
		auth.POST("/notifications", handlers.CreateNotification)
		auth.PUT("/notifications/:id", handlers.UpdateNotification)
		auth.DELETE("/notifications/:id", handlers.DeleteNotification)
		auth.POST("/notifications/test", handlers.TestNotification)

		auth.GET("/audit", handlers.GetAuditLog)

		auth.GET("/autobackup", handlers.GetBackupConfig)
		auth.PUT("/autobackup", handlers.UpdateBackupConfig)
		auth.POST("/autobackup/trigger", handlers.TriggerBackupNow)
	}

	r.GET("/favicon.png", func(c *gin.Context) {
		c.Data(http.StatusOK, "image/png", faviconData)
	})
	pwa := map[string]string{
		"/manifest.webmanifest": "application/manifest+json",
		"/sw.js":                "text/javascript; charset=utf-8",
		"/icon-192.png":         "image/png",
		"/icon-512.png":         "image/png",
		"/apple-touch-icon.png": "image/png",
	}
	for path, ct := range pwa {
		path, ct := path, ct
		r.GET(path, func(c *gin.Context) {
			data, err := pwaFS.ReadFile("static" + path)
			if err != nil {
				c.Status(http.StatusNotFound)
				return
			}
			if path == "/sw.js" {
				c.Header("Cache-Control", "no-cache")
			}
			c.Data(http.StatusOK, ct, data)
		})
	}

	r.GET("/lang/:file", func(c *gin.Context) {
		f := c.Param("file")
		code := strings.TrimSuffix(f, ".json")
		if f == code || !handlers.SupportedLanguages[code] || code == "en" {
			c.Status(http.StatusNotFound)
			return
		}
		data, err := langFS.ReadFile("static/lang/" + f)
		if err != nil {
			c.Status(http.StatusNotFound)
			return
		}
		c.Header("Cache-Control", "no-cache")
		c.Data(http.StatusOK, "application/json; charset=utf-8", data)
	})

	r.NoRoute(func(c *gin.Context) {
		data, _ := staticFS.ReadFile("static/index.html")
		c.Data(http.StatusOK, "text/html; charset=utf-8", data)
	})

	port := os.Getenv("PORT")
	if port == "" {
		port = "3000"
	}
	r.Run(":" + port)
}
