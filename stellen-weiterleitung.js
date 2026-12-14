// Die offenen Stellen stehen auf realnorth.ch (Entscheid 14.12.2026).
// /stellen/ und /en/jobs/ leiten dorthin weiter. Alte Links mit Anker – etwa
// aus LinkedIn – landen direkt bei der passenden Stelle. Ohne JavaScript
// greift das meta refresh der Seite und fuehrt auf die Stellenuebersicht.
//
// Als Datei und nicht inline: die CSP erlaubt nur script-src 'self'.
(function () {
  var en = /^\/(?:[^/]+\/)?en\//.test(location.pathname);
  var ziele = en
    ? {
        '#chefbauleitung': 'https://realnorth.ch/en/senior-construction-manager/',
        '#junior-bauleitung': 'https://realnorth.ch/en/junior-construction-manager/',
      }
    : {
        '#chefbauleitung': 'https://realnorth.ch/chefbauleiter-in-100/',
        '#junior-bauleitung': 'https://realnorth.ch/junior-bauleiter-in-100/',
      };
  var uebersicht = en ? 'https://realnorth.ch/en/careers/' : 'https://realnorth.ch/jobs/';
  location.replace(ziele[location.hash] || uebersicht);
})();
