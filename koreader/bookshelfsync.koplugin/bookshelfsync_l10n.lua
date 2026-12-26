-- KOReader's own translations don't know this plugin's texts, so they are here.
-- To add a language, copy the "de" table.
local gettext = require("gettext")

local texts = {
    de = {
        ["Bookshelf"] = "Bücherregal",
        ["Reading list"] = "Leseliste",
        ["Reading list (%1)"] = "Leseliste (%1)",
        ["Finished books"] = "Gelesene Bücher",
        ["Finished books (%1)"] = "Gelesene Bücher (%1)",
        ["Add a book"] = "Buch eintragen",
        ["Open book: put on the reading list"] = "Geöffnetes Buch auf die Leseliste setzen",
        ["Open book: mark as finished"] = "Geöffnetes Buch als gelesen eintragen",
        ["Synchronize now"] = "Jetzt abgleichen",
        ["Synchronize now (%1 waiting)"] = "Jetzt abgleichen (%1 wartend)",
        ["Settings"] = "Einstellungen",
        ["Connect to your site"] = "Mit deiner Webseite verbinden",
        ["Connected to %1"] = "Verbunden mit %1",
        ["Ask when a book is finished"] = "Am Ende eines Buchs nachfragen",
        ["Disconnect"] = "Verbindung trennen",
        ["Disconnect? The books on this device are removed, those on your site stay."] =
            "Verbindung trennen? Die Bücher auf diesem Gerät werden entfernt, auf deiner Webseite bleiben sie.",
        ["%1 changes haven't reached your site yet and would be lost."] =
            "%1 Änderungen sind noch nicht auf deiner Webseite und gingen verloren.",
        ["Address of your site"] = "Adresse deiner Webseite",
        ["Code from the plugin's page (Tools › Bookshelf Sync)"] = "Code aus WordPress (Werkzeuge › Bookshelf Sync)",
        ["Connect"] = "Verbinden",
        ["Connecting…"] = "Verbinde …",
        ["Connected."] = "Verbunden.",
        ["The code is wrong or has expired. Create a new one."] = "Der Code ist falsch oder abgelaufen. Erzeuge einen neuen.",
        ["Bookshelf Sync wasn't found at this address. Is the plugin active there?"] =
            "Unter dieser Adresse wurde Bookshelf Sync nicht gefunden. Ist das Plugin dort aktiv?",
        ["This address isn't encrypted (http). Others on the same network could read along. Connect anyway?"] =
            "Diese Adresse ist nicht verschlüsselt (http). Andere im selben Netz könnten mitlesen. Trotzdem verbinden?",
        ["Please connect to your site first (Settings)."] = "Bitte verbinde dich zuerst mit deiner Webseite (Einstellungen).",
        ["Synchronizing…"] = "Gleiche ab …",
        ["Up to date."] = "Alles auf dem neuesten Stand.",
        ["Your site wasn't reached. Changes are kept and sent later."] =
            "Deine Webseite war nicht erreichbar. Änderungen bleiben gespeichert und werden später gesendet.",
        ["Your site wasn't reached. Please check the address and the Wi-Fi."] =
            "Deine Webseite war nicht erreichbar. Bitte prüfe die Adresse und das WLAN.",
        ["Your site refused the key of this device. Please connect again."] =
            "Deine Webseite hat den Schlüssel dieses Geräts abgelehnt. Bitte neu verbinden.",
        ["Your site answered with an error. Changes are kept and sent later."] =
            "Deine Webseite hat einen Fehler gemeldet. Änderungen bleiben gespeichert und werden später gesendet.",
        ["Your site refused these changes:"] = "Diese Änderungen hat deine Webseite abgelehnt:",
        ["Nothing here yet. Tap + to add a book."] = "Hier ist noch nichts. Mit + trägst du ein Buch ein.",
        ["Title"] = "Titel",
        ["Author"] = "Autorin oder Autor",
        ["Cancel"] = "Abbrechen",
        ["Save"] = "Speichern",
        ["Edit"] = "Bearbeiten",
        ["Delete"] = "Löschen",
        ["Delete “%1” from your bookshelf?"] = "„%1“ aus dem Bücherregal löschen?",
        ["Finished"] = "Gelesen",
        ["Back to the reading list"] = "Zurück auf die Leseliste",
        ["Change rating or date"] = "Bewertung oder Datum ändern",
        ["How did you like “%1”?"] = "Wie hat dir „%1“ gefallen?",
        ["No rating"] = "Ohne Bewertung",
        ["Finished on: %1"] = "Gelesen am: %1",
        ["Finished on"] = "Gelesen am",
        ["unknown"] = "unbekannt",
        ["Set"] = "Übernehmen",
        ["Already on your reading list."] = "Steht schon auf deiner Leseliste.",
        ["Already among your finished books."] = "Steht schon bei deinen gelesenen Büchern.",
        ["Put on the reading list."] = "Auf die Leseliste gesetzt.",
        ["Put on the shelf."] = "Ins Regal gestellt.",
        ["Put “%1” on your bookshelf as finished?"] = "„%1“ als gelesen ins Bücherregal stellen?",
        ["Not now"] = "Jetzt nicht",
    },
}

return function(text)
    local lang = (G_reader_settings and G_reader_settings:readSetting("language") or ""):match("^%a%a")
    return texts[lang] and texts[lang][text] or gettext(text)
end
