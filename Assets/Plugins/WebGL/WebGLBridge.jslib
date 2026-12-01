mergeInto(LibraryManager.library, {
    OpenURLInNewTab: function(urlPtr) {
        var url = UTF8ToString(urlPtr);
        window.open(url, "_blank");
    },

    GetEggoLevel: function() {
        return window.EggoAccount ? window.EggoAccount.getState().completedLevel : 0;
    },
    GetEggoLanguage: function() {
        return window.EggoAccount ? Math.max(0, ["en", "pl", "ru"].indexOf(window.EggoAccount.getLanguage())) : 0;
    },
    ShowEggoCycleCelebration: function() {
        return window.EggoCycle && window.EggoCycle.showCelebration() ? 1 : 0;
    },
    ShowEggoCycleReset: function() {
        if (window.EggoCycle) window.EggoCycle.showReset();
    },

    RegisterEggoAccountReceiver: function(objectNamePtr) {
        if (window.EggoAccount) window.EggoAccount.registerUnity(UTF8ToString(objectNamePtr));
    },

    IsEggoAccountReady: function() {
        return window.EggoAccount && window.EggoAccount.getState().ready ? 1 : 0;
    },

    IsEggoSignedIn: function() {
        return window.EggoAccount && window.EggoAccount.getState().uid ? 1 : 0;
    },

    CanPlayEggoLevel: function(level) {
        return window.EggoAccount ? (window.EggoAccount.hasAccess(level) ? 1 : 0) : (level === 1 ? 1 : 0);
    },

    BeginEggoLevel: function(level, requestId) {
        if (window.EggoAccount) void window.EggoAccount.beginSession(level, requestId);
    },

    RequestEggoRegistration: function() {
        if (window.EggoAccount) window.EggoAccount.requestRegistration();
        else console.error("EggO requires the EggOAccount WebGL template for sign-in.");
    },

    OpenEggoAccount: function() {
        if (window.EggoAccount) window.EggoAccount.open();
    },

    SetEggoPointerCursor: function(hand) {
        var canvas = Module["canvas"];
        if (canvas) canvas.style.cursor = hand === 1 ? "pointer" : "default";
    },

    SaveEggoLevel: function(level) {
        if (window.EggoAccount) void window.EggoAccount.saveProgress(level);
    },

    ShowEggoPayments: function(level) {
        if (window.EggoPayments) window.EggoPayments.show(level);
    },

    ShowEggoPurchaseFeedback: function() {
        if (window.EggoCheckoutReturn) window.EggoCheckoutReturn.showFeedback();
    },

    SetEggoAccountLanguage: function(index) {
        if (window.EggoAccount) window.EggoAccount.setLanguage(index);
    }
});
