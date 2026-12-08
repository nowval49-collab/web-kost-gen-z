document.addEventListener("DOMContentLoaded", function () {

    // ANIMASI SCROLL
    const revealElements = document.querySelectorAll(".reveal");

    const observer = new IntersectionObserver(
        function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add("visible");
                    observer.unobserve(entry.target);
                }
            });
        },
        {
            threshold: 0.15
        }
    );

    revealElements.forEach(function (element) {
        observer.observe(element);
    });

    // FAVORITE BUTTON
    const favoriteButtons = document.querySelectorAll(".favorite-btn");

    favoriteButtons.forEach(function (button) {

        button.addEventListener("click", function () {

            button.classList.toggle("active");

            const icon = button.querySelector("i");

            if (button.classList.contains("active")) {
                icon.classList.remove("fa-regular");
                icon.classList.add("fa-solid");
            } else {
                icon.classList.remove("fa-solid");
                icon.classList.add("fa-regular");
            }

        });

    });

    // MOBILE MENU
    const menuToggle = document.getElementById("menuToggle");

    if (menuToggle) {

        menuToggle.addEventListener("click", function () {

            let menu = document.querySelector(".nav-menu");

            if (!menu) return;

            menu.classList.toggle("mobile-open");

        });

    }

});